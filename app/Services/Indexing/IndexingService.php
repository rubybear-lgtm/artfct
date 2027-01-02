<?php

namespace App\Services\Indexing;

use App\Models\ArtifactIndexEntry;
use App\Models\Review;
use App\Models\Team;
use Illuminate\Support\Carbon;

/**
 * Orchestrates one artifact's indexing (spec 12): render only if needed,
 * extract, persist the extracted text, chunk with provenance, embed,
 * upsert. Called from `IndexArtifactJob` (the retryable/dead-letterable
 * queue path) and directly from `reembed()` (which never renders again —
 * DoD: "re-embedding runs without re-rendering").
 */
final class IndexingService
{
    public function __construct(
        private readonly RendererContract $renderer,
        private readonly EmbeddingsContract $embeddings,
        private readonly VectorIndexContract $vectorIndex,
    ) {}

    /**
     * @param  array{agent: ?string, repo_url: ?string, commit_sha: ?string}  $provenance
     *
     * @throws RenderTimeoutException bubbles up so the queued job's retry/
     *                                backoff/dead-letter handling applies.
     */
    public function indexArtifact(Team $team, string $artifactId, string $html, array $provenance, ?int $version = null): ArtifactIndexEntry
    {
        $extracted = ExtractionHeuristics::extractWithoutRender($html);

        if ($extracted === null) {
            $rendered = true;
            $result = $this->renderer->render($team->slug, $artifactId, $html);
            $text = ExtractionHeuristics::appendSearchMeta(
                ExtractionHeuristics::withoutLeadingTitle($result->text, $result->title),
                $html,
            );
            $title = $result->title;
            $headings = $result->headings;
        } else {
            $rendered = false;
            $text = $extracted['text'];
            $title = $extracted['title'];
            $headings = $extracted['headings'];
        }

        $values = [
            'rendered' => $rendered,
            'extracted_text' => $text,
            'title' => $title,
            'headings' => $headings,
            'extracted_at' => Carbon::now(),
        ];

        // A caller that does not know the version (the console reindex and the
        // backfill command) must not erase a version a Worker event already
        // recorded; null means "indexed before versioning", not "unknown".
        if ($version !== null) {
            $values['version'] = $version;
        }

        $entry = ArtifactIndexEntry::query()->updateOrCreate(
            ['team_id' => $team->id, 'artifact_id' => $artifactId],
            $values,
        );

        $this->embedAndUpsert($team, $artifactId, $entry, $provenance);

        return $entry;
    }

    /**
     * Re-embeds an already-extracted artifact using its stored text — no
     * renderer call at all.
     *
     * @param  array{agent: ?string, repo_url: ?string, commit_sha: ?string}  $provenance
     */
    public function reembed(Team $team, string $artifactId, array $provenance): void
    {
        $entry = ArtifactIndexEntry::query()
            ->where('team_id', $team->id)
            ->where('artifact_id', $artifactId)
            ->firstOrFail();

        $this->embedAndUpsert($team, $artifactId, $entry, $provenance);
    }

    /**
     * Re-indexes the closing notes of the artifact's closed reviews (RUB-717)
     * without touching its page text. Runs on close, on a note edit, and from
     * the review note job. An empty set of notes removes them.
     */
    public function indexReviewNotes(Team $team, string $artifactId): void
    {
        $chunks = $this->embedChunks($team, $artifactId, $this->noteSpecs($team, $artifactId), []);

        $this->vectorIndex->replaceSourceChunks($team->slug, $artifactId, VectorChunk::SOURCE_CLOSING_NOTE, $chunks);
    }

    public function removeFromIndex(Team $team, string $artifactId): void
    {
        $this->vectorIndex->deleteArtifactVectors($team->slug, $artifactId);
    }

    /**
     * The text that gets chunked and embedded. Spec 12 extracts the title and
     * headings along with the visible text, so a rendered page whose body is
     * empty is still findable by its title and headings, and a title the body
     * does not repeat is embedded ahead of it. The stored extraction itself is
     * left as the renderer returned it.
     */
    private function embeddableText(ArtifactIndexEntry $entry): string
    {
        $text = trim((string) $entry->extracted_text);
        $title = trim((string) $entry->title);

        if ($text === '') {
            $headings = implode(' ', array_filter(array_map('trim', (array) $entry->headings)));

            return trim(implode("\n", array_filter([$title, $headings])));
        }

        return $title !== '' && ! str_contains($text, $title) ? $title."\n".$text : $text;
    }

    /**
     * Page text and closing notes are written together, because a full upsert
     * replaces every chunk of the artifact.
     *
     * @param  array{agent: ?string, repo_url: ?string, commit_sha: ?string}  $provenance
     */
    private function embedAndUpsert(Team $team, string $artifactId, ?ArtifactIndexEntry $entry, array $provenance): void
    {
        $pageSpecs = $entry === null ? [] : $this->pageSpecs($entry);
        $chunks = $this->embedChunks($team, $artifactId, [...$pageSpecs, ...$this->noteSpecs($team, $artifactId)], $provenance);

        if ($chunks === []) {
            $this->vectorIndex->deleteArtifactVectors($team->slug, $artifactId);

            return;
        }

        $this->vectorIndex->upsertChunks($team->slug, $artifactId, $chunks);
    }

    /**
     * @return list<array{text: string, source: string, version: ?int, createdAt: string}>
     */
    private function pageSpecs(ArtifactIndexEntry $entry): array
    {
        return array_map(fn (string $text): array => [
            'text' => $text,
            'source' => VectorChunk::SOURCE_PAGE,
            'version' => $entry->version,
            'createdAt' => $entry->extracted_at->toIso8601String(),
        ], Chunker::chunk($this->embeddableText($entry)));
    }

    /**
     * One spec per chunk of each closed review's closing note. The note is
     * tagged with the version the review closed on, not the current version.
     *
     * @return list<array{text: string, source: string, version: ?int, createdAt: string}>
     */
    private function noteSpecs(Team $team, string $artifactId): array
    {
        $specs = [];
        $reviews = Review::query()
            ->where('team_id', $team->id)
            ->where('artifact_id', $artifactId)
            ->whereNotNull('closed_at')
            ->whereNotNull('closing_note')
            ->orderBy('id')
            ->get();

        foreach ($reviews as $review) {
            foreach (Chunker::chunk((string) $review->closing_note) as $text) {
                $specs[] = [
                    'text' => $text,
                    'source' => VectorChunk::SOURCE_CLOSING_NOTE,
                    'version' => $review->closing_version,
                    'createdAt' => $review->closed_at->toIso8601String(),
                ];
            }
        }

        return $specs;
    }

    /**
     * Embeds every spec in one call and builds the chunks. Only the page text
     * carries the artifact's provenance; a note's chunks inherit it at search time.
     *
     * @param  list<array{text: string, source: string, version: ?int, createdAt: string}>  $specs
     * @param  array{agent?: ?string, repo_url?: ?string, commit_sha?: ?string}  $provenance
     * @return list<VectorChunk>
     */
    private function embedChunks(Team $team, string $artifactId, array $specs, array $provenance): array
    {
        if ($specs === []) {
            return [];
        }

        $vectors = $this->embeddings->embed(array_column($specs, 'text'));

        $chunks = [];
        foreach ($specs as $index => $spec) {
            $isPage = $spec['source'] === VectorChunk::SOURCE_PAGE;
            $chunks[] = new VectorChunk(
                text: $spec['text'],
                vector: $vectors[$index],
                artifactId: $artifactId,
                orgId: $team->slug,
                createdAt: $spec['createdAt'],
                agent: $isPage ? ($provenance['agent'] ?? null) : null,
                repoUrl: $isPage ? ($provenance['repo_url'] ?? null) : null,
                commitSha: $isPage ? ($provenance['commit_sha'] ?? null) : null,
                source: $spec['source'],
                sourceVersion: $spec['version'],
            );
        }

        return $chunks;
    }
}
