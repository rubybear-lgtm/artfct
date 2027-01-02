<?php

use App\Contracts\ArtifactContentSource;
use App\Contracts\ArtifactDirectory;
use App\Enums\AuditEventType;
use App\Enums\ReviewApp;
use App\Enums\ReviewMonitoring;
use App\Enums\ReviewOutcome;
use App\Enums\ReviewVerdictKind;
use App\Enums\TeamRole;
use App\Models\ArtifactComment;
use App\Models\ArtifactEvent;
use App\Models\AuditEvent;
use App\Models\Review;
use App\Models\ReviewSeat;
use App\Models\ReviewSignoff;
use App\Models\Team;
use App\Models\User;
use App\Services\Artifacts\FakeArtifactDirectory;
use App\Services\Auth\OrgJwtService;
use App\Services\Reviews\ArtifactSnapshot;
use App\Services\Reviews\ReviewActor;
use App\Services\Reviews\ReviewException;
use App\Services\Reviews\ReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/*
 * RUB-714: the review page in the web app. Access follows the artifact viewer;
 * every rule is in ReviewService. Approval is a signed-in browser write, and
 * the negative cases here are the ones a regression would open.
 */

const RP_ARTIFACT_ID = 'rpv0000000a1b';

/** Seeds the artifact at version 1 in the team, with its page HTML. */
function rpSeedArtifact(Team $team, string $html = '<h1>Rollout plan</h1><p>Revenue grew 12% in Q3.</p>'): void
{
    /** @var FakeArtifactDirectory $directory */
    $directory = app(ArtifactDirectory::class);
    $directory->seedArtifact([
        'id' => RP_ARTIFACT_ID,
        'org_id' => $team->slug,
        'user_id' => 1,
        'title' => 'Rollout plan',
        'content_hash' => md5($html),
        'created_at' => now()->subDay()->toIso8601String(),
        'revoked_at' => null,
        'provenance' => ['agent' => 'cursor', 'repo_url' => null, 'commit_sha' => null],
    ]);
    app(ArtifactContentSource::class)->seed($team->slug, RP_ARTIFACT_ID, $html, version: 1);
    $directory->seedVersions(RP_ARTIFACT_ID, [['version' => 1, 'created_at' => now()->toIso8601String()]], 1);
}

/** Publishes version 2 with the given page HTML. */
function rpPublishVersion(Team $team, string $html): void
{
    /** @var FakeArtifactDirectory $directory */
    $directory = app(ArtifactDirectory::class);
    app(ArtifactContentSource::class)->seed($team->slug, RP_ARTIFACT_ID, $html, version: 2);
    $directory->seedVersions(RP_ARTIFACT_ID, [
        ['version' => 1, 'created_at' => now()->subHour()->toIso8601String()],
        ['version' => 2, 'created_at' => now()->toIso8601String()],
    ], 2);
}

function rpSnapshot(int $version = 1): ArtifactSnapshot
{
    return new ArtifactSnapshot(RP_ARTIFACT_ID, $version, 'Rollout plan');
}

function rpActor(User $user): ReviewActor
{
    return new ReviewActor($user->id, "user:{$user->id}", null, signedInBrowser: true);
}

/** A review on v1 started by $starter, with the given seat labels. */
function rpStartReview(Team $team, User $starter, array $seatLabels = ['Claude seat', 'Cursor seat']): Review
{
    return app(ReviewService::class)->start(
        $team,
        new ReviewActor($starter->id, "user:{$starter->id}"),
        rpSnapshot(),
        'Is the rollout plan ready?',
        $seatLabels,
        'start-'.$starter->id,
    );
}

function rpPageUrl(): string
{
    return route('artifacts.review', ['artifactId' => RP_ARTIFACT_ID]);
}

beforeEach(function () {
    config(['services.worker.base_url' => 'https://worker.test']);
    configureSigning(testSigningKey());
    configureArtifactLinks();
    $this->team = Team::factory()->create();
    rpSeedArtifact($this->team);
});

test('a guest is sent to sign in before the review page', function () {
    $this->get(rpPageUrl())->assertRedirect(route('login'));
});

test('a signed-in user outside the artifact team gets the same 404 as a missing artifact', function () {
    $outsider = User::factory()->create();

    $this->actingAs($outsider)->get(rpPageUrl())->assertNotFound();
    $this->actingAs($outsider)->post(route('artifacts.review.approve', ['artifactId' => RP_ARTIFACT_ID]))->assertNotFound();
    expect(ReviewSignoff::query()->count())->toBe(0);
});

test('a team member without access to the artifact gets nothing from the review page', function () {
    $otherTeam = Team::factory()->create();
    $member = memberOfTeam($this->team, TeamRole::Member);
    $hiddenArtifactId = 'rpv0000000h1dd';
    app(ArtifactDirectory::class)->seedArtifact([
        'id' => $hiddenArtifactId,
        'org_id' => $otherTeam->slug,
        'user_id' => 1,
        'title' => 'Not yours',
        'content_hash' => md5('x'),
        'created_at' => now()->toIso8601String(),
        'revoked_at' => null,
    ]);

    $this->actingAs($member)
        ->get(route('artifacts.review', ['artifactId' => $hiddenArtifactId]))
        ->assertNotFound();

    rpStartReview($this->team, $member);
    $this->actingAs($member)
        ->post(route('artifacts.review.approve', ['artifactId' => $hiddenArtifactId]))
        ->assertNotFound();
    expect(ReviewSignoff::query()->count())->toBe(0);
});

test('a member with access sees the page with the question, outline and current version', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $member);

    $this->actingAs($member)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->component('artifacts/review')
        ->where('artifact.version', 1)
        ->where('review.question', 'Is the rollout plan ready?')
        ->where('review.label', 'open')
        ->where('review.isStarter', true)
        ->has('outline', 1, fn (Assert $heading) => $heading->where('text', 'Rollout plan')->where('level', 1)->etc())
        ->has('seats', 2)
        ->where('canApprove', true));
});

test('approval writes a sign-off for the current version and a review.approved event', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $member);

    $this->actingAs($member)
        ->post(route('artifacts.review.approve', ['artifactId' => RP_ARTIFACT_ID]))
        ->assertRedirect(rpPageUrl());

    $signoff = ReviewSignoff::query()->sole();
    expect($signoff->user_id)->toBe($member->id)->and($signoff->version)->toBe(1);
    expect(ArtifactEvent::query()->where('event_type', 'review.approved')->count())->toBe(1);

    $this->actingAs($member)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('review.label', 'approved')
        ->where('viewerSignedOff', true)
        ->where('canApprove', false));
});

test('an approval is pinned to its version and reads stale after a new version', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $member);
    $this->actingAs($member)->post(route('artifacts.review.approve', ['artifactId' => RP_ARTIFACT_ID]));

    rpPublishVersion($this->team, '<h1>Rollout plan</h1><p>Revenue grew 14% in Q3.</p>');

    $this->actingAs($member)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('artifact.version', 2)
        ->where('review.label', 'open')
        ->where('review.labelNote', 'v1 approved, v2 not reviewed')
        ->where('viewerSignedOff', false)
        ->where('canApprove', true));
});

test('an MCP or API token cannot approve, and the route refuses it', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $member);
    $token = OrgJwtService::default()->mint($this->team, $member, TeamRole::Member)['token'];

    $this->withToken($token)
        ->post(route('artifacts.review.approve', ['artifactId' => RP_ARTIFACT_ID]))
        ->assertRedirect(route('login'));

    expect(ReviewSignoff::query()->count())->toBe(0);
});

test('the service refuses approval from any actor that is not a signed-in browser', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    $review = rpStartReview($this->team, $member);
    $agentActor = new ReviewActor($member->id, 'conn:42', 'Claude Code', signedInBrowser: false);
    $userActor = new ReviewActor($member->id, "user:{$member->id}", null, signedInBrowser: false);

    foreach ([$agentActor, $userActor] as $actor) {
        expect(fn () => app(ReviewService::class)->signOff($review, $actor, rpSnapshot()))
            ->toThrow(fn (ReviewException $e) => $e->errorCode === 'approval_needs_browser');
    }

    expect(ReviewSignoff::query()->count())->toBe(0);
});

test('only the starter or a team admin can add, remove or reset a seat', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $otherMember = memberOfTeam($this->team, TeamRole::Member);
    $viewer = memberOfTeam($this->team, TeamRole::Viewer);
    $admin = memberOfTeam($this->team, TeamRole::Admin);
    $review = rpStartReview($this->team, $starter, ['Claude seat']);
    $seat = $review->seats()->first();
    $url = fn (string $name, array $extra = []) => route($name, ['artifactId' => RP_ARTIFACT_ID] + $extra);

    $this->actingAs($otherMember)->post($url('artifacts.review.seats.store'), ['label' => 'Intruder'])->assertSessionHasErrors('review');
    $this->actingAs($viewer)->post($url('artifacts.review.seats.store'), ['label' => 'Intruder'])->assertSessionHasErrors('review');
    $this->actingAs($otherMember)->post($url('artifacts.review.seats.reset', ['seatId' => $seat->id]))->assertSessionHasErrors('review');
    $this->actingAs($viewer)->delete($url('artifacts.review.seats.remove', ['seatId' => $seat->id]))->assertSessionHasErrors('review');
    expect($review->seats()->count())->toBe(1);
    expect($review->seats()->first()->removed_at)->toBeNull();

    $this->actingAs($starter)->post($url('artifacts.review.seats.store'), ['label' => 'Gemini seat'])->assertRedirect(rpPageUrl());
    $this->actingAs($admin)->post($url('artifacts.review.seats.store'), ['label' => 'Admin seat'])->assertRedirect(rpPageUrl());
    expect($review->seats()->count())->toBe(3);

    $this->actingAs($admin)->delete($url('artifacts.review.seats.remove', ['seatId' => $seat->id]))->assertRedirect(rpPageUrl());
    expect($seat->refresh()->removed_at)->not->toBeNull();
});

test('resetting a seat retires the old code', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $review = rpStartReview($this->team, $starter, ['Claude seat']);
    $seat = $review->seats()->first();
    $service = app(ReviewService::class);
    $oldCode = $service->seatCode($review, $seat);

    $this->actingAs($starter)
        ->post(route('artifacts.review.seats.reset', ['artifactId' => RP_ARTIFACT_ID, 'seatId' => $seat->id]))
        ->assertRedirect(rpPageUrl());

    $agent = new ReviewActor($starter->id, 'conn:7', 'Cursor');
    expect(fn () => $service->join($review->refresh(), $agent, rpSnapshot(), $oldCode, ReviewApp::Cursor, 'gpt'))
        ->toThrow(fn (ReviewException $e) => $e->errorCode === 'seat_not_found');
    expect($service->seatCode($review, $seat->refresh()))->not->toBe($oldCode);
});

test('a removed seat refuses its holder on the next call', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $review = rpStartReview($this->team, $starter, ['Claude seat']);
    $seat = $review->seats()->first();
    $service = app(ReviewService::class);
    $code = $service->seatCode($review, $seat);
    $service->removeSeat($review, new ReviewActor($starter->id, "user:{$starter->id}"), rpSnapshot(), $seat->id);

    expect(fn () => $service->join($review->refresh(), new ReviewActor($starter->id, 'conn:9'), rpSnapshot(), $code, ReviewApp::Cursor, 'gpt'))
        ->toThrow(fn (ReviewException $e) => $e->errorCode === 'seat_removed');
});

test('invites are shown to the starter only', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $other = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $starter, ['Claude seat']);

    $this->actingAs($other)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('invites', [])
        ->where('canManageSeats', false));

    $this->actingAs($starter)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->has('invites', 1)
        ->where('canManageSeats', true));
});

test('a comment whose quote is gone from the current version is outdated', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    $review = rpStartReview($this->team, $member, ['Claude seat']);
    $seat = $review->seats()->first();
    ArtifactComment::factory()->create([
        'team_id' => $this->team->id,
        'artifact_id' => RP_ARTIFACT_ID,
        'review_seat_id' => $seat->id,
        'version' => 1,
        'body' => 'The 12% number needs a source.',
        'quote' => 'Revenue grew 12% in Q3.',
    ]);

    $this->actingAs($member)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->has('comments', 1, fn (Assert $comment) => $comment->where('outdated', false)->etc()));

    rpPublishVersion($this->team, '<h1>Rollout plan</h1><p>Revenue grew 14% in Q3.</p>');

    $this->actingAs($member)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->has('comments', 1, fn (Assert $comment) => $comment->where('outdated', true)->etc()));
});

test('a signed-in comment files under the person seat and can request changes', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    $review = rpStartReview($this->team, $starter, ['Claude seat']);

    $this->actingAs($reviewer)
        ->post(route('artifacts.review.comments.store', ['artifactId' => RP_ARTIFACT_ID]), ['body' => 'Check the churn numbers.', 'request_changes' => true])
        ->assertRedirect(rpPageUrl());

    $seat = ReviewSeat::query()->where('joined_user_id', $reviewer->id)->sole();
    expect($seat->label)->toBe($reviewer->name);
    expect(ArtifactComment::query()->where('review_seat_id', $seat->id)->value('body'))->toBe('Check the churn numbers.');
    expect($seat->latestVerdict()?->verdict->value)->toBe('changes');
    expect($review->refresh()->isOpen())->toBeTrue();
    expect(app(ReviewService::class)->standing($review, rpSnapshot())->label->value)->toBe('changes_requested');
});

test('the page text and outline ignore scripts and tags', function () {
    $html = '<style>p{color:red}</style><h2>Plan &amp; scope</h2><script>alert(1)</script><p>Revenue <b>grew</b> 12%.</p>';

    expect(ReviewService::pageText($html))->toBe('Plan & scope Revenue grew 12%.')
        ->and(ReviewService::outline($html))->toBe([['level' => 2, 'text' => 'Plan & scope']]);
    expect(ReviewService::isOutdated('grew 12%', ReviewService::pageText($html)))->toBeFalse()
        ->and(ReviewService::isOutdated('grew 14%', ReviewService::pageText($html)))->toBeTrue()
        ->and(ReviewService::isOutdated(null, ReviewService::pageText($html)))->toBeFalse()
        ->and(ReviewService::isOutdated('grew 14%', null))->toBeFalse();
});

test('the service refuses approval from a signed-in user who is not on the review team', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    $review = rpStartReview($this->team, $member);
    $outsider = User::factory()->create();

    expect(fn () => app(ReviewService::class)->signOff($review, rpActor($outsider), rpSnapshot()))
        ->toThrow(fn (ReviewException $e) => $e->errorCode === 'not_a_team_member');
    expect(ReviewSignoff::query()->count())->toBe(0);
});

test('approving a new version records a second sign-off for that version', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $member);
    $this->actingAs($member)->post(route('artifacts.review.approve', ['artifactId' => RP_ARTIFACT_ID]));

    rpPublishVersion($this->team, '<h1>Rollout plan</h1><p>Revenue grew 14% in Q3.</p>');
    $this->actingAs($member)->post(route('artifacts.review.approve', ['artifactId' => RP_ARTIFACT_ID]))->assertRedirect(rpPageUrl());

    expect(ReviewSignoff::query()->orderBy('version')->pluck('version')->all())->toBe([1, 2]);
    $this->actingAs($member)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('review.label', 'approved')
        ->where('review.labelNote', null));
});

test('the activity list shows only the events of the page current review', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    $service = app(ReviewService::class);
    $actor = new ReviewActor($member->id, "user:{$member->id}");
    $first = rpStartReview($this->team, $member, ['Claude seat']);
    $this->actingAs($member)->post(route('artifacts.review.approve', ['artifactId' => RP_ARTIFACT_ID]));
    $service->close($first, $actor, new ArtifactSnapshot($first->artifact_id, 1), ReviewOutcome::Proceed, 'Ship it');
    $service->start($this->team, $actor, rpSnapshot(), 'Second round?', ['Gemini seat'], 'second-round');

    $this->actingAs($member)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('review.question', 'Second round?')
        ->has('activity', 1)
        ->where('activity.0.type', 'review.started'));
});

test('a person who only commented does not hold up an agent seat or the all-in state', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    $review = rpStartReview($this->team, $starter, ['Claude seat']);
    $service = app(ReviewService::class);

    $this->actingAs($reviewer)
        ->post(route('artifacts.review.comments.store', ['artifactId' => RP_ARTIFACT_ID]), ['body' => 'Looks fine to me.'])
        ->assertRedirect(rpPageUrl());

    $agentSeat = ReviewSeat::query()->where('review_id', $review->id)->where('label', 'Claude seat')->sole();
    $code = $service->seatCode($review, $agentSeat);
    $agent = new ReviewActor($starter->id, 'conn:agent-1');
    $service->join($review, $agent, rpSnapshot(), $code, ReviewApp::Claude, 'test-model');

    $waitingWhileAgentIsOut = $service->status($review, rpActor($starter), rpSnapshot())['next'];
    expect($waitingWhileAgentIsOut)->toContain('Claude seat')->not->toContain($reviewer->name);

    $service->submit($review, $agent, rpSnapshot(), $code, 1, ReviewVerdictKind::Approve, 'Fine.', ReviewMonitoring::NoneReported, 'agent-verdict');

    $status = $service->status($review, rpActor($starter), rpSnapshot());
    expect($status['next'])->toStartWith('Every seat has a verdict on v1')
        ->and($status['waiting'] ?? null)->toBeNull();
});

test('the page frames the artifact on an isolated origin with a signed link, minted once on a full load', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $member);

    $response = $this->actingAs($member)->get(rpPageUrl());

    $response->assertInertia(fn (Assert $page) => $page
        ->component('artifacts/review')
        ->where('frameUrl', fn (string $url): bool => str_contains($url, '.artfct.dev/p/'.RP_ARTIFACT_ID.'/?token=')));
    expect(AuditEvent::query()->where('event_type', AuditEventType::ArtifactLinkMinted)->count())->toBe(1);
});

test('a partial reload of the review page does not mint a frame link', function () {
    $member = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $member);
    $version = (string) ($this->actingAs($member)->get(rpPageUrl())->viewData('page')['version'] ?? '');
    expect(AuditEvent::query()->where('event_type', AuditEventType::ArtifactLinkMinted)->count())->toBe(1);

    $partial = $this->actingAs($member)
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $version,
            'X-Inertia-Partial-Component' => 'artifacts/review',
            'X-Inertia-Partial-Data' => 'seats',
        ])
        ->get(rpPageUrl());

    $partial->assertOk();
    expect($partial->json('props'))->toHaveKey('seats')
        ->and($partial->json('props'))->not->toHaveKey('frameUrl')
        ->and(AuditEvent::query()->where('event_type', AuditEventType::ArtifactLinkMinted)->count())->toBe(1);
});

test('the starter can close the review with an outcome and a note, and the page shows the closed state', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $review = rpStartReview($this->team, $starter);

    $this->actingAs($starter)
        ->post(route('artifacts.review.close', ['artifactId' => RP_ARTIFACT_ID]), ['outcome' => 'revise', 'closing_note' => 'Add a rollback step first.'])
        ->assertRedirect(rpPageUrl());

    expect($review->refresh())
        ->outcome->toBe(ReviewOutcome::Revise)
        ->closing_note->toBe('Add a rollback step first.')
        ->closed_at->not->toBeNull();

    $this->actingAs($starter)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('review.state', 'closed')
        ->where('review.outcome', 'revise')
        ->where('review.closingNote', 'Add a rollback step first.')
        ->where('canClose', false));
});

test('a team admin who did not start the review can close it', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $admin = memberOfTeam($this->team, TeamRole::Admin);
    $review = rpStartReview($this->team, $starter);

    $this->actingAs($admin)
        ->post(route('artifacts.review.close', ['artifactId' => RP_ARTIFACT_ID]), ['outcome' => 'proceed'])
        ->assertRedirect(rpPageUrl());

    expect($review->refresh()->outcome)->toBe(ReviewOutcome::Proceed);
});

test('a member who is not the starter or an admin cannot close the review, and the page shows no control', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $otherMember = memberOfTeam($this->team, TeamRole::Member);
    $review = rpStartReview($this->team, $starter);

    $this->actingAs($otherMember)
        ->post(route('artifacts.review.close', ['artifactId' => RP_ARTIFACT_ID]), ['outcome' => 'dropped'])
        ->assertSessionHasErrors('review');

    expect($review->refresh())
        ->isOpen()->toBeTrue()
        ->outcome->toBeNull();

    $this->actingAs($otherMember)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('canClose', false));
});

test('closing needs a known outcome', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $starter);

    $this->actingAs($starter)
        ->post(route('artifacts.review.close', ['artifactId' => RP_ARTIFACT_ID]), ['outcome' => 'approved'])
        ->assertSessionHasErrors('outcome');
});

/*
 * RUB-718: comments anchored to quoted text on the framed page.
 */

function rpCommentUrl(): string
{
    return route('artifacts.review.comments.store', ['artifactId' => RP_ARTIFACT_ID]);
}

test('a comment on selected text keeps its quote and gives the frame an anchor', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $starter);

    $this->actingAs($starter)->post(rpCommentUrl(), [
        'body' => 'Check this figure.',
        'quote' => 'Revenue grew 12%',
        'quote_prefix' => 'Rollout plan',
        'quote_suffix' => 'in Q3.',
    ])->assertRedirect(rpPageUrl())->assertInertiaFlashMissing('toast');

    $this->actingAs($starter)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('comments.0.quote', 'Revenue grew 12%')
        ->where('comments.0.outdated', false)
        ->where('comments.0.anchor', ['quote' => 'Revenue grew 12%', 'prefix' => 'Rollout plan', 'suffix' => 'in Q3.']));
});

test('a selection the server cannot find on the page is saved on the whole page', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $starter);

    $this->actingAs($starter)->post(rpCommentUrl(), [
        'body' => 'The chart looks off.',
        'quote' => 'Bar drawn by a script',
        'quote_prefix' => 'Rollout',
    ])->assertRedirect(rpPageUrl())->assertInertiaFlash('toast.type', 'info');

    $comment = ArtifactComment::query()->sole();
    expect($comment->body)->toBe('The chart looks off.')
        ->and($comment->quote)->toBeNull()
        ->and($comment->quote_prefix)->toBeNull();
});

test('a quote over the limits is refused and nothing is posted', function (array $fields) {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $starter);

    $this->actingAs($starter)->post(rpCommentUrl(), ['body' => 'Hello'] + $fields)
        ->assertSessionHasErrors(array_keys($fields));

    expect(ArtifactComment::query()->count())->toBe(0);
})->with([
    'quote' => [['quote' => str_repeat('q', 1001)]],
    'prefix' => [['quote_prefix' => str_repeat('p', 201)]],
    'suffix' => [['quote_suffix' => str_repeat('s', 201)]],
    'not text' => [['quote' => ['a']]],
]);

test('the frame is given nothing that is not already on the page', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $review = rpStartReview($this->team, $starter);
    $seat = $review->seats()->first();
    $write = fn (array $fields) => ArtifactComment::query()->create([
        'team_id' => $this->team->id,
        'artifact_id' => RP_ARTIFACT_ID,
        'author_user_id' => (string) $starter->id,
        'body' => 'Agent finding',
        'review_seat_id' => $seat->id,
        'version' => 1,
    ] + $fields);
    $write(['quote' => 'Revenue grew 12%', 'quote_prefix' => 'seat code abc123', 'quote_suffix' => 'someone@example.com']);
    $write(['quote' => 'Text that was removed']);

    $this->actingAs($starter)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('comments.0.anchor', ['quote' => 'Revenue grew 12%', 'prefix' => null, 'suffix' => null])
        ->where('comments.1.outdated', true)
        ->where('comments.1.anchor', null));

    // A page that cannot be read leaves the frame with nothing to highlight.
    expect(app(ReviewService::class)->pageComments($review, null)[0]['anchor'])->toBeNull();
});

test('a quote whose words a new version drops shows as outdated and is no longer highlighted', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $starter);
    $this->actingAs($starter)->post(rpCommentUrl(), ['body' => 'Check', 'quote' => 'Revenue grew 12%']);

    rpPublishVersion($this->team, '<h1>Rollout plan</h1><p>Revenue fell.</p>');

    $this->actingAs($starter)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('comments.0.outdated', true)
        ->where('comments.0.anchor', null));
});

test('a selection is found however the markup and the browser break its lines', function () {
    expect(ReviewService::isOutdated("Owner\nAlice", ReviewService::pageText('<dl><dt>Owner</dt><dd>Alice</dd></dl>')))->toBeFalse()
        ->and(ReviewService::isOutdated('Owner Bob', ReviewService::pageText('<p>Owner Alice</p>')))->toBeTrue();
});

test('only the review page asks for the highlight script', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $starter);

    $this->actingAs($starter)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('frameUrl', fn (string $url): bool => str_contains($url, '&artfct_review=1')));
    $this->actingAs($starter)->get(route('artifacts.show', ['artifactId' => RP_ARTIFACT_ID]))->assertInertia(fn (Assert $page) => $page
        ->where('frameUrl', fn (string $url): bool => ! str_contains($url, 'artfct_review')));
});

test('resolving a comment from the review page returns to the review page', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $starter, ['Claude seat']);
    $this->actingAs($reviewer)
        ->post(route('artifacts.review.comments.store', ['artifactId' => RP_ARTIFACT_ID]), ['body' => 'Check the churn numbers.'])
        ->assertRedirect(rpPageUrl());
    $comment = ArtifactComment::query()->sole();
    $resolveUrl = route('artifacts.comments.resolve', ['artifactId' => RP_ARTIFACT_ID, 'commentId' => $comment->id]);

    $this->actingAs($reviewer)
        ->patch($resolveUrl, ['resolved' => true, 'from' => 'review'])
        ->assertRedirect(rpPageUrl());
    expect($comment->fresh()->resolved_at)->not->toBeNull();

    $this->actingAs($reviewer)
        ->patch($resolveUrl, ['resolved' => false, 'from' => 'review'])
        ->assertRedirect(rpPageUrl());
    expect($comment->fresh()->resolved_at)->toBeNull();
});

test('resolving a comment from the artifact page still returns to the artifact page', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $starter, ['Claude seat']);
    $this->actingAs($reviewer)
        ->post(route('artifacts.review.comments.store', ['artifactId' => RP_ARTIFACT_ID]), ['body' => 'Check the churn numbers.']);
    $comment = ArtifactComment::query()->sole();

    $this->actingAs($reviewer)
        ->patch(route('artifacts.comments.resolve', ['artifactId' => RP_ARTIFACT_ID, 'commentId' => $comment->id]), ['resolved' => true])
        ->assertRedirect(route('artifacts.show', ['artifactId' => RP_ARTIFACT_ID]));
    expect($comment->fresh()->resolved_at)->not->toBeNull();
});

test('resolving a review comment is refused to a signed-in user outside the artifact team', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    $outsider = User::factory()->create();
    rpStartReview($this->team, $starter, ['Claude seat']);
    $this->actingAs($reviewer)
        ->post(route('artifacts.review.comments.store', ['artifactId' => RP_ARTIFACT_ID]), ['body' => 'Check the churn numbers.']);
    $comment = ArtifactComment::query()->sole();

    $this->actingAs($outsider)
        ->patch(route('artifacts.comments.resolve', ['artifactId' => RP_ARTIFACT_ID, 'commentId' => $comment->id]), ['resolved' => true, 'from' => 'review'])
        ->assertNotFound();
    expect($comment->fresh()->resolved_at)->toBeNull();
});

test('a reply posted from the review page keeps the reader there and shows under its comment', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    rpStartReview($this->team, $starter, ['Claude seat']);
    $this->actingAs($reviewer)->post(rpCommentUrl(), ['body' => 'Check the churn numbers.']);
    $root = ArtifactComment::query()->sole();

    $this->actingAs($starter)
        ->post(route('artifacts.comments.store', ['artifactId' => RP_ARTIFACT_ID]), ['body' => 'Checked them.', 'parent_id' => $root->id, 'from' => 'review'])
        ->assertRedirect(rpPageUrl());

    $this->actingAs($starter)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->has('comments', 2)
        ->where('comments.1.body', 'Checked them.')
        ->where('comments.1.parent_id', $root->id)
        ->where('comments.1.from_seat', false));

    ArtifactComment::query()->whereKeyNot($root->id)->update(['author_agent' => 'Claude Code']);
    $this->actingAs($starter)->get(rpPageUrl())->assertInertia(fn (Assert $page) => $page
        ->where('comments.1.agent', 'Claude Code'));
});
