<?php

use App\Contracts\ArtifactDirectory;
use App\Enums\ReviewApp;
use App\Enums\ReviewMonitoring;
use App\Enums\ReviewOutcome;
use App\Enums\ReviewVerdictKind;
use App\Enums\TeamRole;
use App\Models\ArtifactEvent;
use App\Models\Review;
use App\Models\ReviewSeat;
use App\Models\ReviewVerdict;
use App\Models\Team;
use App\Models\User;
use App\Services\Reviews\ArtifactSnapshot;
use App\Services\Reviews\ReviewActor;
use App\Services\Reviews\ReviewService;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/*
 * RUB-720: the watch link. An unauthenticated URL that answers one change
 * number for one review, and stops answering when the review closes.
 */

const WL_ARTIFACT_ID = 'wlv0000000a1b';

beforeEach(function () {
    RateLimiter::clear('review-watch-link');
    $this->team = Team::factory()->create();
    $this->starter = memberOfTeam($this->team, TeamRole::Member);
    $this->reviewer = memberOfTeam($this->team, TeamRole::Member);
    wlPage($this->team, $this->starter, WL_ARTIFACT_ID);
});

/** One page on the team. Each review needs a page of its own: one open review per page. */
function wlPage(Team $team, User $owner, string $artifactId): void
{
    app(ArtifactDirectory::class)->seedArtifact([
        'id' => $artifactId,
        'org_id' => $team->slug,
        'user_id' => $owner->id,
        'owner_user_id' => (string) $owner->id,
        'sharing' => 'team',
        'title' => 'Rollout plan',
        'version' => 1,
        'content_hash' => md5($artifactId),
        'created_at' => now()->subDay()->toIso8601String(),
        'revoked_at' => null,
    ]);
}

function wlSnapshot(Review|string $review, int $version = 1): ArtifactSnapshot
{
    return new ArtifactSnapshot($review instanceof Review ? $review->artifact_id : $review, $version, 'Rollout plan');
}

/** Opens a review on a page of its own, so several reviews can run at once. */
function wlStart(Team $team, User $starter, ?string $artifactId = null): Review
{
    $artifactId ??= 'wl'.Str::lower(Str::random(11));

    if ($artifactId !== WL_ARTIFACT_ID) {
        wlPage($team, $starter, $artifactId);
    }

    return app(ReviewService::class)->start(
        $team,
        new ReviewActor($starter->id, "user:{$starter->id}"),
        wlSnapshot($artifactId),
        'Is the rollout ready?',
        ['Claude seat'],
        'wl-'.Str::random(8),
    );
}

/** A seat joins on its own connection and submits a verdict. */
function wlVerdict(Review $review, User $starter, string $label, ReviewVerdictKind $verdict = ReviewVerdictKind::Approve): void
{
    $service = app(ReviewService::class);
    $seat = ReviewSeat::query()->where('review_id', $review->id)->where('label', $label)->sole();
    $code = $service->seatCode($review, $seat);
    $actor = new ReviewActor($starter->id, 'conn:agent');

    if ($seat->joined_actor_id === null) {
        $service->join($review, $actor, wlSnapshot($review), $code, ReviewApp::Claude, 'test-model');
    }

    $service->submit($review, $actor, wlSnapshot($review), $code, 1, $verdict, 'Looks good.', ReviewMonitoring::NoneReported, 'wl-'.Str::random(8));
}

function wlWatchUrl(Review $review): string
{
    return route('api.reviews.watch', ['token' => app(ReviewService::class)->watchToken($review)]);
}

function wlNumber(Review $review): string
{
    return test()->get(wlWatchUrl($review))->assertOk()->getContent();
}

test('the link answers the change number as plain text that nothing can cache or keep', function () {
    $review = wlStart($this->team, $this->starter);

    $response = $this->get(wlWatchUrl($review));

    $response->assertOk();
    expect($response->getContent())->toBe('0')
        ->and($response->getContent())->toMatch('/\A\d+\z/')
        ->and($response->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->getCookies())->toBeEmpty();
});

test('a verdict moves the number', function () {
    $review = wlStart($this->team, $this->starter);
    $before = wlNumber($review);

    wlVerdict($review, $this->starter, 'Claude seat');

    expect(wlNumber($review))->not->toBe($before);
});

test('a blocking comment moves the number and a plain comment does not', function () {
    $review = wlStart($this->team, $this->starter);
    $service = app(ReviewService::class);
    $seat = ReviewSeat::query()->where('review_id', $review->id)->sole();
    $code = $service->seatCode($review, $seat);
    $agent = new ReviewActor($this->starter->id, 'conn:agent');
    $service->join($review, $agent, wlSnapshot($review), $code, ReviewApp::Claude, 'test-model');

    $before = wlNumber($review);
    $service->commentFields($review, $agent, wlSnapshot($review), $code, 1, false, false, 'Rollout');
    expect(wlNumber($review))->toBe($before);

    $service->commentFields($review, $agent, wlSnapshot($review), $code, 1, false, true, 'Rollout');
    expect(wlNumber($review))->not->toBe($before);
});

test('a new version moves the number even when no seat is waiting on it', function () {
    $review = wlStart($this->team, $this->starter, WL_ARTIFACT_ID);
    $before = wlNumber($review);

    app(ReviewService::class)->noteNewVersion($this->team, WL_ARTIFACT_ID);

    expect(wlNumber($review))->not->toBe($before);
});

test('a comment on the page that asks for no change leaves the number alone', function () {
    $review = wlStart($this->team, $this->starter);
    $before = wlNumber($review);

    app(ReviewService::class)->commentOnPage(
        $review,
        new ReviewActor($this->reviewer->id, "user:{$this->reviewer->id}", null, signedInBrowser: true),
        wlSnapshot($review),
        'Fine by me.',
        false,
    );

    expect(wlNumber($review))->toBe($before);
});

test('a refused link gets the same answer whatever the reason', function () {
    $service = app(ReviewService::class);
    $review = wlStart($this->team, $this->starter);
    $other = wlStart($this->team, $this->starter);
    $gone = wlStart($this->team, $this->starter);
    $goneToken = $service->watchToken($gone);
    $gone->delete();
    $closed = wlStart($this->team, $this->starter);
    $closedToken = $service->watchToken($closed);
    $service->close($closed, new ReviewActor($this->starter->id, "user:{$this->starter->id}"), wlSnapshot($closed), ReviewOutcome::Proceed, null);

    $tokens = [
        'bad signature' => $review->public_id.'.'.str_repeat('0', 64),
        'another review’s signature' => $review->public_id.'.'.substr($service->watchToken($other), strlen($other->public_id) + 1),
        'unknown review' => $goneToken,
        'closed review' => $closedToken,
        'no separator' => 'rev_nothing',
    ];

    $answers = collect($tokens)->map(function (string $token): array {
        $response = $this->get('/api/reviews/watch/'.$token);

        return [$response->getStatusCode(), $response->getContent(), $response->headers->get('Content-Type')];
    });

    expect($answers->unique()->values()->all())->toBe([[404, 'Not found', 'text/plain; charset=UTF-8']]);
});

test('a token opens only its own review', function () {
    $service = app(ReviewService::class);
    $mine = wlStart($this->team, $this->starter);
    $theirs = wlStart($this->team, $this->starter);
    $token = $service->watchToken($mine);

    $swapped = $theirs->public_id.'.'.substr($token, strlen($mine->public_id) + 1);

    $this->get('/api/reviews/watch/'.$swapped)->assertNotFound();
    $this->get('/api/reviews/watch/'.$token)->assertOk();
});

test('the link stops answering when the review closes', function () {
    $review = wlStart($this->team, $this->starter);
    $url = wlWatchUrl($review);
    $this->get($url)->assertOk();

    app(ReviewService::class)->close($review, new ReviewActor($this->starter->id, "user:{$this->starter->id}"), wlSnapshot($review), ReviewOutcome::Proceed, null);

    $this->get($url)->assertNotFound();
});

test('one link is rate limited without touching another', function () {
    $busy = wlStart($this->team, $this->starter);
    $quiet = wlStart($this->team, $this->starter);
    $busyUrl = wlWatchUrl($busy);

    foreach (range(1, 30) as $attempt) {
        $this->get($busyUrl)->assertOk();
    }

    $this->get($busyUrl)->assertStatus(429)->assertHeader('Retry-After', '60');
    $this->get(wlWatchUrl($quiet))->assertOk();
});

test('refused requests are limited per client address, and a valid link is not caught by that limit', function () {
    $review = wlStart($this->team, $this->starter);

    foreach (range(1, 120) as $attempt) {
        $this->get('/api/reviews/watch/rev_guess'.$attempt.'.'.str_repeat('1', 64))->assertNotFound();
    }

    $this->get('/api/reviews/watch/rev_guess121.'.str_repeat('1', 64))->assertStatus(429);
    $this->get(wlWatchUrl($review))->assertOk();
});

test('the invite carries the spec’s monitoring request and a watch command bound to its review', function () {
    $review = wlStart($this->team, $this->starter);
    $seat = ReviewSeat::query()->where('review_id', $review->id)->sole();

    $invite = app(ReviewService::class)->invite($review, $seat);

    expect($invite)->toContain(
        "After you submit, keep an eye on the review until it closes:\n",
        "- If you can run background commands, watch `w='".wlWatchUrl($review)."';",
        "call review_status\n  when it returns.\n",
        "- Otherwise, if you can schedule checks, call review_status every few minutes.\n",
        "- Otherwise, tell me you can't monitor, and I'll ask you to look again.\n",
        'If the page gets a new version, review it and submit again.',
    )->and($invite)->toContain('sleep 30; done`')
        ->and($invite)->not->toContain('watch <');
});

test('the link writes nothing: no event, no check-in, no verdict', function () {
    $review = wlStart($this->team, $this->starter);
    $service = app(ReviewService::class);
    $seat = ReviewSeat::query()->where('review_id', $review->id)->sole();
    $service->join($review, new ReviewActor($this->starter->id, 'conn:agent'), wlSnapshot($review), $service->seatCode($review, $seat), ReviewApp::Claude, 'test-model');
    $seat->refresh();
    $checkedIn = $seat->last_checked_in_at;
    $events = ArtifactEvent::query()->count();
    $verdicts = ReviewVerdict::query()->count();

    $this->get(wlWatchUrl($review))->assertOk();
    $this->get('/api/reviews/watch/'.$review->public_id.'.'.str_repeat('0', 64))->assertNotFound();

    expect(ArtifactEvent::query()->count())->toBe($events)
        ->and(ReviewVerdict::query()->count())->toBe($verdicts)
        ->and($seat->fresh()->last_checked_in_at)->toEqual($checkedIn);
});
