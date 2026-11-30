<?php

namespace App\Jobs;

use App\Contracts\ArtifactContentSource;
use App\Models\ArtifactIndexingFailure;
use App\Models\Team;
use App\Services\Indexing\IndexingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * `artifact.created` -> Queue -> render -> extract -> chunk -> embed ->
 * upsert (spec 12). Dispatching this never blocks the deploy response —
 * DoD: "Indexing never blocks a deploy — deploy latency is unchanged with
 * the queue backed up." A render timeout (or any other failure) retries
 * with backoff, then `failed()` dead-letters it with the reason.
 */
class IndexArtifactJob implements ShouldQueue
{
    use Queueable;

    /** @var int */
    public $tries = 3;

    /** @var int */
    public $timeout = 180;

    /**
     * @param  array{agent?: ?string, repo_url?: ?string, commit_sha?: ?string}  $provenance
     */
    public function __construct(
        public readonly int $teamId,
        public readonly string $artifactId,
        public readonly ?string $html = null,
        public readonly array $provenance = [],
        public readonly ?int $version = null,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public static function reindexCacheKey(int $teamId, string $artifactId): string
    {
        return "reindex:{$teamId}:{$artifactId}";
    }

    public function handle(IndexingService $indexer, ?ArtifactContentSource $content = null): void
    {
        $team = Team::query()->findOrFail($this->teamId);
        $html = $this->html;
        $provenance = $this->provenance;
        $version = $this->version;

        if ($html === null) {
            $fetched = ($content ?? app(ArtifactContentSource::class))->fetch($team->slug, $this->artifactId);

            if ($fetched === null) {
                Cache::forget(self::reindexCacheKey($this->teamId, $this->artifactId));

                return;
            }

            $html = $fetched['html'];
            $provenance = [
                'agent' => $fetched['provenance']['agent'] ?? $provenance['agent'] ?? null,
                'repo_url' => $fetched['provenance']['repo_url'] ?? $provenance['repo_url'] ?? null,
                'commit_sha' => $fetched['provenance']['commit_sha'] ?? $provenance['commit_sha'] ?? null,
            ];
            $version = $fetched['version'] ?? $version;
        }

        $indexer->indexArtifact($team, $this->artifactId, $html, $provenance, $version);
        ArtifactIndexingFailure::query()->where('team_id', $this->teamId)->where('artifact_id', $this->artifactId)->delete();
        Cache::forget(self::reindexCacheKey($this->teamId, $this->artifactId));
    }

    /**
     * Dead-letters the attempt: recorded with the reason, surfaced for the
     * console, and — critically — never touches the artifact's own row or
     * serving path (DoD: "A dead-lettered artifact still serves
     * normally").
     */
    public function failed(Throwable $exception): void
    {
        ArtifactIndexingFailure::query()->create([
            'team_id' => $this->teamId,
            'artifact_id' => $this->artifactId,
            'attempts' => $this->attempts(),
            'reason' => $exception->getMessage(),
            'failed_at' => now(),
        ]);
        Cache::forget(self::reindexCacheKey($this->teamId, $this->artifactId));
    }
}
