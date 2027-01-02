<?php

namespace App\Services\Reviews;

use App\Models\Review;
use App\Models\ReviewSeat;
use App\Models\Team;
use App\Models\User;

/**
 * The review page's Inertia props. Reads from ReviewService and shapes the
 * result for the page; it decides nothing. Seat invites go only to the starter.
 */
final class ReviewPageProps
{
    public function __construct(private readonly ReviewService $reviews) {}

    /**
     * @param  array<string, mixed>  $artifact  the artifact as the Worker reports it
     * @return array<string, mixed>
     */
    public function build(Team $team, User $user, ReviewActor $actor, ArtifactSnapshot $snapshot, array $artifact, ?string $html, ?Review $review): array
    {
        $pageText = $html === null ? null : ReviewService::pageText($html);
        $signedOff = $review !== null && $this->reviews->signedOffBy($review, $user->id, $snapshot->version);
        $isStarter = $review !== null && $review->starter_user_id === $user->id;

        return [
            'team' => ['name' => $team->name, 'slug' => $team->slug],
            'artifact' => [
                'id' => $snapshot->artifactId,
                'title' => $snapshot->title,
                'version' => $snapshot->version,
                'versionCount' => (int) ($artifact['version_count'] ?? 1),
            ],
            'outline' => $html === null ? [] : ReviewService::outline($html),
            'review' => $review === null ? null : $this->reviewProps($review, $snapshot, $isStarter),
            'seats' => $review === null ? [] : $this->seatProps($review, $snapshot->version),
            'comments' => $review === null ? [] : $this->reviews->pageComments($review, $pageText),
            'activity' => $review === null ? [] : $this->reviews->activity($review),
            'signoffs' => $review === null ? [] : $this->signoffProps($review),
            'canManageSeats' => $review !== null && $this->reviews->canManage($review, $actor),
            'canApprove' => $review !== null && $review->isOpen() && ! $signedOff,
            'canClose' => $review !== null && $review->isOpen() && $this->reviews->canManage($review, $actor),
            'canEditNote' => $review !== null && ! $review->isOpen() && $this->reviews->canManage($review, $actor),
            'viewerSignedOff' => $signedOff,
            'invites' => $isStarter ? (object) $this->reviews->invites($review) : (object) [],
        ];
    }

    /** @return array<string, mixed> */
    private function reviewProps(Review $review, ArtifactSnapshot $snapshot, bool $isStarter): array
    {
        $standing = $this->reviews->standing($review, $snapshot);

        return [
            'id' => $review->public_id,
            'question' => $review->question,
            'state' => $review->isOpen() ? 'open' : 'closed',
            'outcome' => $review->outcome?->value,
            'closingNote' => $review->closing_note,
            'startedVersion' => $review->started_version,
            'label' => $standing->label->value,
            'labelNote' => $standing->note,
            'starterName' => $review->starter_user_id === null ? null : User::query()->find($review->starter_user_id)?->name,
            'isStarter' => $isStarter,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function seatProps(Review $review, int $currentVersion): array
    {
        return $review->seats()->get()->map(function (ReviewSeat $seat) use ($review, $currentVersion): array {
            $verdict = $seat->latestVerdict();

            return [
                'id' => $seat->id,
                'label' => $seat->label,
                'joined' => $seat->joined_actor_id !== null,
                'removed' => $seat->removed_at !== null,
                'isAuthor' => $this->reviews->isAuthorSeat($review, $seat),
                'app' => $seat->app?->value,
                'saysItIs' => $seat->stated_model,
                'monitoring' => $seat->monitoring->value,
                'verdict' => $verdict === null ? null : [
                    'verdict' => $verdict->verdict->value,
                    'summary' => $verdict->summary,
                    'version' => $verdict->version,
                    'stale' => $verdict->version < $currentVersion,
                ],
            ];
        })->values()->all();
    }

    /** @return list<array{name: ?string, version: int, approvedAt: ?string}> */
    private function signoffProps(Review $review): array
    {
        return $review->signoffs()->with('user')->get()->map(fn ($signoff): array => [
            'name' => $signoff->user->name,
            'version' => $signoff->version,
            'approvedAt' => $signoff->created_at->toIso8601String(),
        ])->values()->all();
    }
}
