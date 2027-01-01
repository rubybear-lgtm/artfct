<?php

use App\Contracts\ArtifactDirectory;
use App\Enums\ReviewApp;
use App\Enums\ReviewMonitoring;
use App\Enums\ReviewOutcome;
use App\Enums\ReviewVerdictKind;
use App\Enums\TeamRole;
use App\Jobs\SendReviewAttentionMail;
use App\Models\ArtifactEvent;
use App\Models\Review;
use App\Models\ReviewSeat;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Reviews\ReviewAttention;
use App\Services\Artifacts\HttpArtifactDirectory;
use App\Services\Events\ArtifactEventFeed;
use App\Services\Reviews\ArtifactSnapshot;
use App\Services\Reviews\ReviewActor;
use App\Services\Reviews\ReviewService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * RUB-715: the starter hears when every verdict is in or verdicts go stale.
 * The mail is queued per review and unique, so a burst sends one mail; the
 * job reads the state when it runs.
 */

const AM_ARTIFACT_ID = 'amv0000000a1b';

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->starter = memberOfTeam($this->team, TeamRole::Member);
    $this->reviewer = memberOfTeam($this->team, TeamRole::Member);
    seedAmArtifact($this->team, 'team', $this->starter);
});

/** The page as the team sees it. A member can open it only while it is shared with the team or they own it. */
function seedAmArtifact(Team $team, string $sharing, User $owner): void
{
    app(ArtifactDirectory::class)->seedArtifact([
        'id' => AM_ARTIFACT_ID,
        'org_id' => $team->slug,
        'user_id' => $owner->id,
        'owner_user_id' => (string) $owner->id,
        'sharing' => $sharing,
        'title' => 'Rollout plan',
        'version' => 1,
        'content_hash' => md5('page'),
        'created_at' => now()->subDay()->toIso8601String(),
        'revoked_at' => null,
    ]);
}

function amSnapshot(int $version = 1): ArtifactSnapshot
{
    return new ArtifactSnapshot(AM_ARTIFACT_ID, $version, 'Rollout plan');
}

/** @param  list<string>  $labels */
function amStart(Team $team, User $starter, array $labels): Review
{
    return app(ReviewService::class)->start(
        $team,
        new ReviewActor($starter->id, "user:{$starter->id}"),
        amSnapshot(),
        'Is the rollout ready?',
        $labels,
        'am-'.Str::random(8),
    );
}

/** An agent on its own connection joins the seat if needed, then submits a verdict. */
function amAgentVerdict(Review $review, User $starter, string $label, ReviewVerdictKind $verdict, int $version = 1, string $connection = 'conn:agent'): void
{
    $service = app(ReviewService::class);
    $seat = ReviewSeat::query()->where('review_id', $review->id)->where('label', $label)->sole();
    $code = $service->seatCode($review, $seat);
    $actor = new ReviewActor($starter->id, $connection);

    if ($seat->joined_actor_id === null) {
        $service->join($review, $actor, amSnapshot($version), $code, ReviewApp::Claude, 'test-model');
    }

    $service->submit($review, $actor, amSnapshot($version), $code, $version, $verdict, "{$verdict->value} on v{$version}.", ReviewMonitoring::NoneReported, 'am-'.Str::random(8));
}

function amPublishVersion(Team $team, int $version): void
{
    DB::transaction(fn () => app(ArtifactEventFeed::class)->appendInCurrentTransaction(
        team: $team,
        eventId: (string) Str::uuid(),
        eventType: 'artifact.version_created',
        artifactId: AM_ARTIFACT_ID,
        actorId: null,
        payload: ['artifact_id' => AM_ARTIFACT_ID, 'version' => $version],
    ));
}

test('the starter is mailed once, when the last verdict lands', function () {
    Notification::fake();
    $review = amStart($this->team, $this->starter, ['Claude seat', 'Cursor seat']);

    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve);
    Notification::assertNothingSent();

    amAgentVerdict($review, $this->starter, 'Cursor seat', ReviewVerdictKind::Approve, 1, 'conn:cursor');
    Notification::assertSentToTimes($this->starter, ReviewAttention::class, 1);
    Notification::assertSentTo($this->starter, ReviewAttention::class, fn (ReviewAttention $notice): bool => $notice->kind === 'all_in');
});

test('a person who only commented does not hold back the all-in mail', function () {
    Notification::fake();
    $review = amStart($this->team, $this->starter, ['Claude seat']);
    app(ReviewService::class)->commentOnPage($review, new ReviewActor($this->reviewer->id, "user:{$this->reviewer->id}", null, signedInBrowser: true), amSnapshot(), 'Looks fine.', false);
    Notification::assertNothingSent();

    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve);

    Notification::assertSentTimes(ReviewAttention::class, 1);
});

test('a new version sends the starter a stale mail that names each seat and carries the re-review prompt', function () {
    Notification::fake();
    $review = amStart($this->team, $this->starter, ['Claude seat']);
    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve);
    $code = app(ReviewService::class)->seatCode($review, ReviewSeat::query()->where('review_id', $review->id)->sole());

    amPublishVersion($this->team, 2);
    app(ReviewService::class)->noteNewVersion($this->team, AM_ARTIFACT_ID);

    Notification::assertSentTo($this->starter, ReviewAttention::class, fn (ReviewAttention $notice): bool => $notice->kind === 'stale' && $notice->version === 2);
    $notice = Notification::sent($this->starter, ReviewAttention::class, fn (ReviewAttention $notice): bool => $notice->kind === 'stale')->first();
    $mail = $notice->toMail($this->starter);

    expect($mail->subject)->toBe('Artfct review: verdicts are stale')
        ->and(implode("\n", $mail->introLines))->toContain('"Claude seat"')
        ->and(implode("\n", $mail->introLines))->toContain("seat {$code}")
        ->and(implode("\n", $mail->introLines))->toContain('review_submit')
        ->and($mail->actionUrl)->toContain(AM_ARTIFACT_ID);
});

test('a burst of versions queues one unique job per review, delayed so quick edits fold together', function () {
    Queue::fake();
    $review = amStart($this->team, $this->starter, ['Claude seat']);
    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve);

    amPublishVersion($this->team, 2);
    amPublishVersion($this->team, 3);
    amPublishVersion($this->team, 4);
    app(ReviewService::class)->noteNewVersion($this->team, AM_ARTIFACT_ID);
    app(ReviewService::class)->noteNewVersion($this->team, AM_ARTIFACT_ID);

    Queue::assertPushed(SendReviewAttentionMail::class, 1);
    Queue::assertPushed(SendReviewAttentionMail::class, fn (SendReviewAttentionMail $job): bool => $job->reviewId === $review->id && $job->delay !== null);
    expect(new SendReviewAttentionMail($review->id))->toBeInstanceOf(ShouldBeUnique::class)
        ->and((new SendReviewAttentionMail($review->id))->uniqueId())->toBe("review-attention:{$review->id}");
});

test('a joined seat with no verdict yet is not made stale by a new version, and a closed review sends nothing', function () {
    Notification::fake();
    $review = amStart($this->team, $this->starter, ['Claude seat']);
    $seat = ReviewSeat::query()->where('review_id', $review->id)->sole();
    app(ReviewService::class)->join($review, new ReviewActor($this->starter->id, 'conn:agent'), amSnapshot(), app(ReviewService::class)->seatCode($review, $seat), ReviewApp::Claude, 'test-model');
    amPublishVersion($this->team, 2);
    app(ReviewService::class)->noteNewVersion($this->team, AM_ARTIFACT_ID);
    (new SendReviewAttentionMail($review->id))->handle(app(ReviewService::class));
    Notification::assertNothingSent();

    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve, 2);
    app(ReviewService::class)->close($review, new ReviewActor($this->starter->id, "user:{$this->starter->id}"), new ArtifactSnapshot($review->artifact_id, 1), ReviewOutcome::Proceed, 'Shipping.');
    Notification::fake();
    amPublishVersion($this->team, 3);
    (new SendReviewAttentionMail($review->id))->handle(app(ReviewService::class));

    Notification::assertNothingSent();
});

test('a further verdict on a review that is already complete does not mail again', function () {
    Notification::fake();
    $review = amStart($this->team, $this->starter, ['Claude seat']);
    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve);
    Notification::assertSentTimes(ReviewAttention::class, 1);

    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Comment);

    Notification::assertSentTimes(ReviewAttention::class, 1);
});

test('the mail goes to the starter and to nobody else on the team', function () {
    Notification::fake();
    $review = amStart($this->team, $this->starter, ['Claude seat']);
    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Changes);
    amPublishVersion($this->team, 2);

    app(ReviewService::class)->noteNewVersion($this->team, AM_ARTIFACT_ID);

    Notification::assertSentTo($this->starter, ReviewAttention::class, fn (ReviewAttention $notice): bool => $notice->kind === 'stale');
    Notification::assertNotSentTo($this->reviewer, ReviewAttention::class);
});

test('a starter who has left the team is not mailed about the review', function () {
    Notification::fake();
    $review = amStart($this->team, $this->starter, ['Claude seat', 'Cursor seat']);
    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve);
    $this->team->members()->detach($this->starter->id);

    amAgentVerdict($review, $this->reviewer, 'Cursor seat', ReviewVerdictKind::Approve, 1, 'conn:cursor');

    Notification::assertNothingSent();
});

test('a starter is not mailed when someone else has made the page private since', function () {
    $review = amStart($this->team, $this->starter, ['Claude seat']);
    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve);
    Notification::fake();
    seedAmArtifact($this->team, 'private', $this->reviewer);

    amPublishVersion($this->team, 2);
    app(ReviewService::class)->noteNewVersion($this->team, AM_ARTIFACT_ID);

    Notification::assertNothingSent();
});

test('a stale notice is not shown to a connection whose user can no longer open the page', function () {
    $review = amStart($this->team, $this->starter, ['Claude seat']);
    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve);
    amPublishVersion($this->team, 2);
    $service = app(ReviewService::class);

    expect($service->staleNotices($this->team, 'conn:agent', $this->starter))->toHaveCount(1);

    $this->team->members()->detach($this->starter->id);
    expect($service->staleNotices($this->team, 'conn:agent', $this->starter))->toBe([]);
});

test('a stale notice is not shown once the artifact is private to its owner', function () {
    $review = amStart($this->team, $this->starter, ['Claude seat']);
    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve);
    amPublishVersion($this->team, 2);
    seedAmArtifact($this->team, 'private', $this->reviewer);

    expect(app(ReviewService::class)->staleNotices($this->team, 'conn:agent', $this->starter))->toBe([]);
});

test('a connection with no seats costs one query for its stale notices', function () {
    $service = app(ReviewService::class);
    DB::flushQueryLog();
    DB::enableQueryLog();

    expect($service->staleNotices($this->team, 'conn:nobody', $this->starter))->toBe([]);

    expect(DB::getQueryLog())->toHaveCount(1);
    DB::disableQueryLog();
});

test('a new version records one review.stale event per review, however often the version event arrives', function () {
    $review = amStart($this->team, $this->starter, ['Claude seat']);
    amAgentVerdict($review, $this->starter, 'Claude seat', ReviewVerdictKind::Approve);
    amPublishVersion($this->team, 2);
    $service = app(ReviewService::class);

    $service->noteNewVersion($this->team, AM_ARTIFACT_ID);
    $service->noteNewVersion($this->team, AM_ARTIFACT_ID);

    $stale = ArtifactEvent::query()->where('event_type', 'review.stale')->get();
    expect($stale)->toHaveCount(1)
        ->and($stale->first()->payload['version'])->toBe(2)
        ->and($stale->first()->payload['review_id'])->toBe($review->public_id)
        ->and(collect($service->activity($review))->pluck('type')->all())->toContain('review.stale')
        ->and(ArtifactEventFeed::FEED_EVENT_TYPES)->toContain('review.stale');
});

test('the queued job reads the page with the starter\'s own credential', function () {
    // The real directory: the fake needs no credential, so it cannot show that a job, with nobody signed in, has one.
    configureSigning(testSigningKey());
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->instance(ArtifactDirectory::class, HttpArtifactDirectory::default());
    Http::fake(['worker.test/*' => Http::response(['id' => AM_ARTIFACT_ID, 'sharing' => 'team', 'version' => 1])]);
    Notification::fake();
    Queue::fake();

    $review = amStart($this->team, $this->starter, ['Security']);
    $reviews = app(ReviewService::class);
    $actor = new ReviewActor($this->reviewer->id, "user:{$this->reviewer->id}");
    $code = $reviews->seatCode($review, $review->seats()->firstOrFail());
    $reviews->join($review, $actor, amSnapshot(), $code, ReviewApp::Other, 'a model');
    $reviews->submit($review, $actor, amSnapshot(), $code, 1, ReviewVerdictKind::Approve, 'Fine.', ReviewMonitoring::NoneReported, 'k1');

    expect(auth()->check())->toBeFalse();
    app()->call([new SendReviewAttentionMail($review->id), 'handle']);

    Notification::assertSentTo($this->starter, ReviewAttention::class);
    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization'));
    expect(auth()->check())->toBeFalse();
});
