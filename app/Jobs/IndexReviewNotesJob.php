<?php

namespace App\Jobs;

use App\Models\Team;
use App\Services\Indexing\IndexingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Re-indexes the closing notes of one artifact's closed reviews (RUB-717)
 * after a review closes or its note is edited. The notes come from the
 * database when the job runs, so a note removed by a purge is never written
 * back: an artifact with no closed reviews has nothing to index.
 */
class IndexReviewNotesJob implements ShouldQueue
{
    use Queueable;

    /** @var int */
    public $tries = 3;

    /** @var int */
    public $timeout = 60;

    public function __construct(
        public readonly int $teamId,
        public readonly string $artifactId,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(IndexingService $indexer): void
    {
        $team = Team::query()->find($this->teamId);

        if ($team === null) {
            return;
        }

        $indexer->indexReviewNotes($team, $this->artifactId);
    }
}
