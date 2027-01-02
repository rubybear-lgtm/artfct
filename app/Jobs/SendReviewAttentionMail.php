<?php

namespace App\Jobs;

use App\Models\Review;
use App\Models\User;
use App\Notifications\Reviews\ReviewAttention;
use App\Services\Reviews\ReviewService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells a review's starter that every verdict is in, or that verdicts went
 * stale. Queued with a delay and unique per review, so a burst of versions or
 * verdicts sends one mail. The state is read when the job runs, not when it was
 * queued, so the mail describes what is true at send time.
 */
class SendReviewAttentionMail implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 900;

    public function __construct(public int $reviewId) {}

    public function uniqueId(): string
    {
        return 'review-attention:'.$this->reviewId;
    }

    public function handle(ReviewService $reviews): void
    {
        $review = Review::query()->find($this->reviewId);
        $starter = $review?->starter_user_id === null ? null : User::query()->find($review->starter_user_id);

        // A starter who left the team or can no longer see the page is not mailed about it.
        if ($review === null || $starter === null || ! $reviews->mayOpenPage($review, $starter)) {
            return;
        }

        $attention = $reviews->attention($review);

        if ($attention === null) {
            return;
        }

        $starter->notify(new ReviewAttention($review, $attention['kind'], $attention['version'], $attention['seats']));
    }
}
