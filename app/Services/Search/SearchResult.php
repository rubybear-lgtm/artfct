<?php

namespace App\Services\Search;

/**
 * One search result: "title, description, URL, provenance summary and a
 * snippet — never the full bundle" (spec 13).
 */
final readonly class SearchResult
{
    /** Raw query/passage reranker relevance; model-specific, not the boosted ordering score or a probability. */
    public function __construct(
        public string $id,
        public string $title,
        public ?string $description,
        public string $url,
        public string $snippet,
        public ?string $agent,
        public ?string $repoUrl,
        public ?string $commitSha,
        public float $score,
        /** Longer query-focused excerpt of the selected passage, for callers that cannot open the artifact (MCP). */
        public string $excerpt = '',
        /** The version and update time of the artifact at search time, so a caller can tell later whether a cited source was republished. */
        public ?int $version = null,
        public ?string $updatedAt = null,
        public ?string $artifactType = null,
        public ?string $model = null,
        /**
         * Review standing at search time, or null when the viewer may not open the
         * page or it has no review: status, note, approved_version and approvals
         * (who approved which version, and when). Never comment text.
         *
         * @var array{status: string, note: ?string, approved_version: ?int, approvals: list<array{name: ?string, version: int, approved_at: string}>}|null
         */
        public ?array $review = null,
        /** The version the matched text was written against: the indexed page, or the version a closing note closed on. */
        public ?int $textVersion = null,
        /** Which text matched: VectorChunk::SOURCE_PAGE or VectorChunk::SOURCE_CLOSING_NOTE. */
        public ?string $textSource = null,
    ) {}
}
