<?php

use App\Contracts\ArtifactDirectory;
use App\Enums\TeamRole;
use App\Models\ArtifactComment;
use App\Models\ArtifactEvent;
use App\Models\Review;
use App\Models\ReviewSeat;
use App\Models\ReviewSignoff;
use App\Models\Team;
use App\Models\User;
use App\Services\Auth\OrgJwtService;
use App\Services\Events\ArtifactEventFeed;
use App\Services\Reviews\ArtifactSnapshot;
use App\Services\Reviews\ReviewActor;
use App\Services\Reviews\ReviewException;
use App\Services\Reviews\ReviewService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * RUB-713 / spec 45: reviews through the hosted MCP tools. Each "session" is a
 * separate credential, so the server sees a separate connection.
 */

const REVIEWED_ARTIFACT_ID = 'rev0000000a1b';

/** The page as the fake Worker serves it; tests publish by bumping `version`. */
function reviewedPage(): stdClass
{
    static $page;

    return $page ??= new stdClass;
}

beforeEach(function () {
    reviewedPage()->version = 1;
    reviewedPage()->hiddenFrom = [];
    config(['services.worker.base_url' => 'https://worker.test']);
    configureSigning(testSigningKey());
    Http::fake(['worker.test/v1/artifacts/*' => function (Request $request) {
        if (in_array($request->header('Authorization')[0] ?? '', reviewedPage()->hiddenFrom, true)) {
            return Http::response([], 404);
        }

        return Http::response(['id' => REVIEWED_ARTIFACT_ID, 'version' => reviewedPage()->version, 'title' => 'Rollout plan']);
    }]);
    $this->team = Team::factory()->create();
    app(ArtifactDirectory::class)->seedArtifact([
        'id' => REVIEWED_ARTIFACT_ID,
        'org_id' => $this->team->slug,
        'user_id' => 1,
        'owner_user_id' => null,
        'sharing' => 'team',
        'title' => 'Rollout plan',
        'version' => 1,
        'content_hash' => md5('page'),
        'created_at' => now()->subDay()->toIso8601String(),
        'revoked_at' => null,
    ]);
});

/** @return array{token: string, user: User, client: string} */
function reviewSession(Team $team, string $client = 'test-client', ?User $user = null, TeamRole $role = TeamRole::Member): array
{
    $user ??= memberOfTeam($team, $role);

    return ['token' => OrgJwtService::default()->mint($team, $user, $role)['token'], 'user' => $user, 'client' => $client];
}

/**
 * @param  array{token: string, user: User, client: string}  $session
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function reviewCall(array $session, string $tool, array $arguments): array
{
    return test()->flushHeaders()
        ->withToken($session['token'])
        ->withHeaders(['MCP-Client-Name' => $session['client']])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]])
        ->assertOk()
        ->json('result');
}

/** The structured result of a call that must succeed. */
function reviewOk(array $session, string $tool, array $arguments): array
{
    $result = reviewCall($session, $tool, $arguments);
    expect($result['isError'] ?? false)->toBeFalse(json_encode($result));

    return $result['structuredContent'];
}

/** The error code of a call that must be refused. */
function reviewRefused(array $session, string $tool, array $arguments): string
{
    $result = reviewCall($session, $tool, $arguments);
    expect($result['isError'] ?? false)->toBeTrue(json_encode($result));

    return $result['structuredContent']['code'] ?? 'validation';
}

/**
 * Reads the review id and seat code out of an invite, the way an agent that
 * was only pasted the text would.
 *
 * @return array{review_id: string, seat: string}
 */
function seatFromInvite(string $invite): array
{
    preg_match('/review (rev_[a-z0-9]+), seat ([a-f0-9]+)\./', $invite, $matches);

    return ['review_id' => $matches[1], 'seat' => $matches[2]];
}

/**
 * @param  list<string>  $seats
 * @return list<array{review_id: string, seat: string}>
 */
function startReview(array $session, array $seats = ['Security', 'Product'], string $key = 'start-1'): array
{
    $started = reviewOk($session, 'review_start', [
        'artifact_id' => REVIEWED_ARTIFACT_ID, 'question' => 'Is this safe to ship?', 'seats' => $seats, 'idempotency_key' => $key,
    ]);

    return array_map(fn (array $seat): array => seatFromInvite($seat['invite']), $started['seats']);
}

function joinSeat(array $session, array $seat, string $app = 'other', string $model = 'test-model'): array
{
    return reviewOk($session, 'review_join', $seat + ['app' => $app, 'model' => $model]);
}

function submitVerdict(array $session, array $seat, string $verdict = 'approve', ?int $version = null, string $key = 'verdict-1'): array
{
    return reviewOk($session, 'review_submit', $seat + [
        'version' => $version ?? reviewedPage()->version, 'verdict' => $verdict, 'summary' => "My view: {$verdict}.", 'idempotency_key' => $key,
    ]);
}

test('a review collects verdicts from two other sessions using only the pasted text', function () {
    $main = reviewSession($this->team, 'claude-ai');
    [$security, $product] = startReview($main);
    $codex = reviewSession($this->team, 'codex-mcp-client');
    $cursor = reviewSession($this->team, 'cursor-vscode');

    $joined = joinSeat($codex, $security);
    expect($joined['version'])->toBe(1)
        ->and($joined['question'])->toBe('Is this safe to ship?')
        ->and($joined['next'])->toContain('review_submit');
    joinSeat($cursor, $product);
    submitVerdict($codex, $security);
    $submitted = submitVerdict($cursor, $product, 'comment');
    expect($submitted['next'])->toContain('review_status');

    $status = reviewOk($main, 'review_status', ['artifact_id' => REVIEWED_ARTIFACT_ID]);

    expect($status['review_id'])->toBe($security['review_id'])
        ->and(array_column($status['seats'], 'label'))->toBe(['Security', 'Product'])
        ->and(array_column(array_column($status['seats'], 'verdict'), 'verdict'))->toBe(['approve', 'comment'])
        ->and($status['untrusted'])->toBeTrue()
        ->and($status['next'])->toContain('review_close');
});

test('the invite asks the agent to join and to monitor, without a watch link', function () {
    $main = reviewSession($this->team);
    $invite = reviewOk($main, 'review_start', [
        'artifact_id' => REVIEWED_ARTIFACT_ID, 'question' => 'OK?', 'seats' => ['One'], 'idempotency_key' => 'k',
    ])['seats'][0]['invite'];

    expect($invite)->toContain('Call review_join', 'which app and', 'review_status every few minutes', 'you can\'t monitor')
        ->and($invite)->not->toContain('watch <', 'background commands', 'http');
});

test('only the person who started the review is shown invites, and only for empty seats', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $reviewer = reviewSession($this->team);
    joinSeat($reviewer, $security);

    $forStarter = reviewOk($main, 'review_status', ['review_id' => $security['review_id']])['seats'];
    $forReviewer = reviewOk($reviewer, 'review_status', ['review_id' => $security['review_id']])['seats'];

    expect($forStarter[0])->not->toHaveKey('invite')
        ->and($forStarter[1]['invite'])->toContain($security['review_id'])
        ->and(json_encode($forReviewer))->not->toContain('Join Artfct review');
});

test('another connection cannot take a filled seat, and the same one rejoins with its comments and verdict', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $codex = reviewSession($this->team, 'codex');
    joinSeat($codex, $security);
    reviewOk($codex, 'add_artifact_comment', $security + ['id' => REVIEWED_ARTIFACT_ID, 'version' => 1, 'body' => 'No rollback step.']);
    submitVerdict($codex, $security, 'changes');

    // Even the same person in another app is another connection.
    $sameUserElsewhere = reviewSession($this->team, 'cursor', $codex['user']);
    expect(reviewRefused($sameUserElsewhere, 'review_join', $security + ['app' => 'cursor', 'model' => 'm']))->toBe('seat_taken')
        ->and(reviewRefused($sameUserElsewhere, 'review_submit', $security + ['version' => 1, 'verdict' => 'approve', 'summary' => 's', 'idempotency_key' => 'x']))->toBe('seat_not_joined')
        ->and(reviewRefused($sameUserElsewhere, 'add_artifact_comment', $security + ['id' => REVIEWED_ARTIFACT_ID, 'version' => 1, 'body' => 'as you']))->toBe('seat_not_joined')
        ->and(ArtifactComment::query()->count())->toBe(1);

    $again = joinSeat($codex, $security);

    expect($again['your_verdict']['verdict'])->toBe('changes')
        ->and(array_column($again['your_comments'], 'body'))->toBe(['No rollback step.'])
        ->and(ArtifactEvent::query()->where('event_type', 'review.joined')->count())->toBe(1);
});

test('of two joins on one empty seat at the same moment exactly one wins', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $late = reviewSession($this->team);

    // A rival takes the seat after this join has read it as empty.
    $raced = false;
    ReviewSeat::retrieved(function (ReviewSeat $seat) use (&$raced): void {
        if (! $raced && $seat->label === 'Security' && $seat->joined_actor_id === null) {
            $raced = true;
            ReviewSeat::query()->whereKey($seat->id)->update(['joined_actor_id' => 'conn:rival']);
        }
    });

    expect(reviewRefused($late, 'review_join', $security + ['app' => 'codex', 'model' => 'm']))->toBe('seat_taken')
        ->and($raced)->toBeTrue()
        ->and(ArtifactEvent::query()->where('event_type', 'review.joined')->count())->toBe(0);
});

test('joining needs an app and a model', function (array $arguments, string $missing) {
    $main = reviewSession($this->team);
    [$security] = startReview($main);

    $result = reviewCall($main, 'review_join', $security + $arguments);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain($missing)
        ->and(ReviewSeat::query()->whereNotNull('joined_actor_id')->count())->toBe(0);
})->with([
    'no app' => [['model' => 'm'], 'app'],
    'no model' => [['app' => 'codex'], 'model'],
    'an unknown app' => [['app' => 'emacs', 'model' => 'm'], 'app'],
]);

test('the app the connection names wins over the app the agent states', function (string $client, string $stated, string $shown) {
    $main = reviewSession($this->team);
    [$security] = startReview($main);

    expect(joinSeat(reviewSession($this->team, $client), $security, $stated)['app'])->toBe($shown);
})->with([
    'codex says it is claude' => ['codex-mcp-client', 'claude', 'codex'],
    'claude code says it is the claude app' => ['claude-code', 'claude', 'claude-code'],
    'the claude app' => ['claude-ai', 'other', 'claude'],
    'chatgpt' => ['openai-mcp', 'codex', 'chatgpt'],
    'an unrecognised client keeps the stated app' => ['my-own-agent', 'zed', 'zed'],
]);

test('a member who cannot open the page cannot join, read or start with a valid code', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $outsider = reviewSession($this->team);
    reviewedPage()->hiddenFrom = ["Bearer {$outsider['token']}"];

    expect(reviewRefused($outsider, 'review_join', $security + ['app' => 'codex', 'model' => 'm']))->toBe('artifact_not_found')
        ->and(reviewRefused($outsider, 'review_status', ['review_id' => $security['review_id']]))->toBe('artifact_not_found')
        ->and(reviewRefused($outsider, 'review_status', ['artifact_id' => REVIEWED_ARTIFACT_ID]))->toBe('artifact_not_found')
        ->and(reviewRefused($outsider, 'review_start', ['artifact_id' => REVIEWED_ARTIFACT_ID, 'question' => 'q', 'seats' => ['A'], 'idempotency_key' => 'o']))->toBe('artifact_not_found')
        ->and(ReviewSeat::query()->whereNotNull('joined_actor_id')->count())->toBe(0);
});

test('someone from another team cannot join with a valid code', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $stranger = reviewSession(Team::factory()->create());

    expect(reviewRefused($stranger, 'review_join', $security + ['app' => 'codex', 'model' => 'm']))->toBe('review_not_found')
        ->and(reviewRefused($stranger, 'review_status', ['review_id' => $security['review_id']]))->toBe('review_not_found')
        ->and(ReviewSeat::query()->whereNotNull('joined_actor_id')->count())->toBe(0);
});

test('removing someone from the team stops their next call', function (string $tool, array $arguments) {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $reviewer = reviewSession($this->team);
    joinSeat($reviewer, $security);

    $this->team->memberships()->where('user_id', $reviewer['user']->id)->delete();

    expect(reviewRefused($reviewer, $tool, $arguments + $security + ['id' => REVIEWED_ARTIFACT_ID, 'artifact_id' => null]))->toBe('not_a_team_member')
        ->and(ArtifactComment::query()->count())->toBe(0)
        ->and(Review::query()->sole()->isOpen())->toBeTrue();
})->with([
    'start' => ['review_start', ['artifact_id' => REVIEWED_ARTIFACT_ID, 'question' => 'q', 'seats' => ['A'], 'idempotency_key' => 'r']],
    'join' => ['review_join', ['app' => 'codex', 'model' => 'm']],
    'submit' => ['review_submit', ['version' => 1, 'verdict' => 'approve', 'summary' => 's', 'idempotency_key' => 'r']],
    'status' => ['review_status', []],
    'close' => ['review_close', ['outcome' => 'proceed']],
    'comment' => ['add_artifact_comment', ['version' => 1, 'body' => 'still here?']],
]);

test('publishing a new version marks verdicts stale, and the seat can look again', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main, ['Security']);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    submitVerdict($codex, $security);

    reviewedPage()->version = 2;
    $stale = reviewOk($main, 'review_status', ['review_id' => $security['review_id']]);

    expect($stale['current_version'])->toBe(2)
        ->and($stale['seats'][0]['verdict']['stale'])->toBeTrue()
        ->and($stale['next'])->toContain('Security');

    // A verdict on the version the agent actually read arrives stale.
    expect(submitVerdict($codex, $security, 'approve', 1, 'late')['stale'])->toBeTrue()
        ->and(submitVerdict($codex, $security, 'approve', 2, 'fresh')['stale'])->toBeFalse()
        ->and(reviewOk($main, 'review_status', ['review_id' => $security['review_id']])['seats'][0]['verdict']['stale'])->toBeFalse()
        ->and(reviewRefused($codex, 'review_submit', $security + ['version' => 3, 'verdict' => 'approve', 'summary' => 's', 'idempotency_key' => 'future']))->toBe('invalid_version');
});

test('a changes verdict warns and the review can still be closed', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main, ['Security']);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    submitVerdict($codex, $security, 'changes');

    $status = reviewOk($main, 'review_status', ['review_id' => $security['review_id']]);
    expect($status['label'])->toBe('changes_requested')
        ->and($status['warnings'])->toBe(['Security asked for changes on v1.']);

    $closed = reviewOk($main, 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'proceed', 'closing_note' => 'Shipping anyway.']);

    expect($closed['state'])->toBe('closed')
        ->and($closed['outcome'])->toBe('proceed')
        ->and($closed['closing_note'])->toBe('Shipping anyway.')
        ->and($closed['warnings'])->toBe(['Security asked for changes on v1.']);
});

test('no MCP call records a sign-off or makes a page read as approved', function () {
    $main = reviewSession($this->team, role: TeamRole::Admin);
    [$security] = startReview($main, ['Security']);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    submitVerdict($codex, $security);

    $open = reviewOk($main, 'review_status', ['review_id' => $security['review_id']]);
    $closed = reviewOk($main, 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'proceed']);

    expect($open['label'])->toBe('open')
        ->and($closed['label'])->toBe('unreviewed')
        ->and($closed['signoffs'])->toBe([])
        ->and(ReviewSignoff::query()->count())->toBe(0)
        ->and(reviewRefused($main, 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'approved']))->toBe('validation')
        ->and(reviewRefused($codex, 'review_submit', $security + ['version' => 1, 'verdict' => 'approved', 'summary' => 's', 'idempotency_key' => 'z']))->toBe('validation');
});

test('a person\'s sign-off reads as approved until the page changes', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    ReviewSignoff::factory()->create(['review_id' => Review::query()->sole()->id, 'user_id' => $main['user']->id, 'version' => 1]);

    $approved = reviewOk($main, 'review_status', ['review_id' => $security['review_id']]);
    reviewedPage()->version = 2;
    $later = reviewOk($main, 'review_status', ['review_id' => $security['review_id']]);

    expect($approved['label'])->toBe('approved')
        ->and($approved['signoffs'][0]['name'])->toBe($main['user']->name)
        ->and($later['label'])->toBe('open')
        ->and($later['label_note'])->toBe('v1 approved, v2 not reviewed')
        ->and($later['state'])->toBe('open');
});

test('the author\'s own seat is marked and does not count', function () {
    $main = reviewSession($this->team);
    [$own] = startReview($main, ['Me']);
    expect(joinSeat($main, $own)['is_author_seat'])->toBeTrue();
    submitVerdict($main, $own, 'changes');

    $status = reviewOk($main, 'review_status', ['review_id' => $own['review_id']]);

    expect($status['seats'][0]['is_author'])->toBeTrue()
        ->and($status['seats'][0]['counts_toward_approval'])->toBeFalse()
        ->and($status['label'])->toBe('open')
        ->and($status['warnings'])->toBe([]);
});

test('a second open review on the same page is refused until the first closes', function () {
    $main = reviewSession($this->team);
    [$seat] = startReview($main);
    $other = reviewSession($this->team);
    $arguments = ['artifact_id' => REVIEWED_ARTIFACT_ID, 'question' => 'Again?', 'seats' => ['A'], 'idempotency_key' => 'second'];

    $refusal = reviewCall($other, 'review_start', $arguments);
    expect($refusal['structuredContent']['code'])->toBe('review_already_open')
        ->and($refusal['structuredContent']['review_id'])->toBe($seat['review_id'])
        ->and(Review::query()->count())->toBe(1);

    reviewOk($main, 'review_close', ['review_id' => $seat['review_id'], 'outcome' => 'dropped']);
    reviewOk($other, 'review_start', $arguments);

    expect(Review::query()->latest('id')->first()->previous_review_id)->toBe(Review::query()->oldest('id')->first()->id);
});

test('retrying a write with its idempotency key changes nothing', function () {
    $main = reviewSession($this->team);
    $first = startReview($main, ['Security']);
    expect(startReview($main, ['Security']))->toBe($first)
        ->and(Review::query()->count())->toBe(1)
        ->and(reviewRefused($main, 'review_start', ['artifact_id' => REVIEWED_ARTIFACT_ID, 'question' => 'Other', 'seats' => ['Security'], 'idempotency_key' => 'start-1']))->toBe('idempotency_conflict');

    [$security] = $first;
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    submitVerdict($codex, $security);
    reviewOk($main, 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'revise', 'closing_note' => 'n']);

    // Lost responses are retried after the close and still answer.
    submitVerdict($codex, $security);
    reviewOk($main, 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'revise', 'closing_note' => 'n']);

    expect(ReviewSeat::query()->sole()->verdicts()->count())->toBe(1)
        ->and(reviewRefused($codex, 'review_submit', $security + ['version' => 1, 'verdict' => 'changes', 'summary' => 's', 'idempotency_key' => 'verdict-1']))->toBe('idempotency_conflict')
        ->and(ArtifactEvent::query()->where('event_type', 'review.closed')->count())->toBe(1);
});

test('a closed review takes no more joins, verdicts, comments or outcomes', function () {
    $main = reviewSession($this->team);
    [$security, $product] = startReview($main);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    reviewOk($main, 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'proceed']);

    expect(reviewRefused(reviewSession($this->team), 'review_join', $product + ['app' => 'codex', 'model' => 'm']))->toBe('review_closed')
        ->and(reviewRefused($codex, 'review_submit', $security + ['version' => 1, 'verdict' => 'approve', 'summary' => 's', 'idempotency_key' => 'k']))->toBe('review_closed')
        ->and(reviewRefused($codex, 'add_artifact_comment', $security + ['id' => REVIEWED_ARTIFACT_ID, 'version' => 1, 'body' => 'late']))->toBe('review_closed')
        ->and(reviewRefused($main, 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'dropped']))->toBe('review_closed')
        ->and(reviewOk($main, 'review_status', ['review_id' => $security['review_id']])['seats'][1])->not->toHaveKey('invite');
});

test('only the starter or a team admin closes a review', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $member = reviewSession($this->team);

    expect(reviewRefused($member, 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'dropped']))->toBe('not_review_starter')
        ->and(Review::query()->sole()->isOpen())->toBeTrue();

    reviewOk(reviewSession($this->team, role: TeamRole::Admin), 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'dropped']);
});

test('a viewer role cannot take part, because it cannot comment', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $viewer = reviewSession($this->team, role: TeamRole::Viewer);

    expect(json_encode(reviewCall($viewer, 'review_join', $security + ['app' => 'codex', 'model' => 'm'])))->toContain('comments:write')
        ->and(ReviewSeat::query()->whereNotNull('joined_actor_id')->count())->toBe(0);
});

test('a removed seat and a reset code are refused, and a reset seat starts without a verdict', function () {
    $main = reviewSession($this->team);
    [$security, $product] = startReview($main);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    submitVerdict($codex, $security, 'changes');

    ReviewSeat::query()->where('label', 'Product')->update(['removed_at' => now()]);
    ReviewSeat::query()->where('label', 'Security')->update(['joined_actor_id' => null, 'joined_user_id' => null, 'code_generation' => 2]);

    expect(reviewRefused($codex, 'review_join', $product + ['app' => 'codex', 'model' => 'm']))->toBe('seat_removed')
        ->and(reviewRefused($codex, 'review_join', $security + ['app' => 'codex', 'model' => 'm']))->toBe('seat_not_found');

    $seats = reviewOk($main, 'review_status', ['review_id' => $security['review_id']])['seats'];
    expect($seats[0]['verdict'])->toBeNull();

    $newCode = seatFromInvite($seats[0]['invite']);
    $next = reviewSession($this->team);
    expect($newCode['seat'])->not->toBe($security['seat'])
        ->and(joinSeat($next, $newCode)['your_verdict'])->toBeNull();
    // The new holder may reuse the old holder's key without colliding with it.
    submitVerdict($next, $newCode);
});

test('a seat files blocking findings with a quote, and resolving clears them', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main, ['Security']);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    $finding = reviewOk($codex, 'add_artifact_comment', $security + [
        'id' => REVIEWED_ARTIFACT_ID, 'version' => 1, 'body' => 'No rollback.', 'blocking' => true,
        'quote' => 'Deploy on Friday', 'quote_prefix' => 'We will ', 'quote_suffix' => ' at five',
    ]);
    $expected = ['seat' => 'Security', 'version' => 1, 'blocking' => true, 'quote' => 'Deploy on Friday', 'quote_prefix' => 'We will ', 'quote_suffix' => ' at five'];

    $status = reviewOk($main, 'review_status', ['review_id' => $security['review_id']]);
    expect($finding['review'])->toBe($expected)
        ->and($status['blocking_comments'][0]['review'])->toBe($expected)
        ->and($status['warnings'])->toBe(['1 blocking comment(s) still open.'])
        ->and(reviewOk($main, 'list_artifact_comments', ['id' => REVIEWED_ARTIFACT_ID])['comments'][0]['review'])->toBe($expected);

    reviewOk($main, 'resolve_artifact_comment', ['id' => REVIEWED_ARTIFACT_ID, 'comment_id' => $finding['id']]);

    expect(reviewOk($main, 'review_status', ['review_id' => $security['review_id']])['blocking_comments'])->toBe([]);
});

test('review fields on a comment are checked', function (array $arguments, string $code) {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    $root = reviewOk($codex, 'add_artifact_comment', ['id' => REVIEWED_ARTIFACT_ID, 'body' => 'root']);
    $arguments = array_map(fn (mixed $value): mixed => $value === ':root' ? $root['id'] : $value, $arguments);

    expect(reviewRefused($codex, 'add_artifact_comment', $arguments + ['id' => REVIEWED_ARTIFACT_ID, 'body' => 'b'] + $security))->toBe($code)
        ->and(ArtifactComment::query()->count())->toBe(1);
})->with([
    'no version' => [[], 'validation'],
    'a version that does not exist' => [['version' => 9], 'invalid_version'],
    'a blocking reply' => [['version' => 1, 'parent_id' => ':root', 'blocking' => true], 'invalid_request'],
    'context without a quote' => [['version' => 1, 'quote_prefix' => 'x'], 'invalid_request'],
]);

test('blocking and quote mean nothing outside a review', function () {
    $main = reviewSession($this->team);

    expect(reviewRefused($main, 'add_artifact_comment', ['id' => REVIEWED_ARTIFACT_ID, 'body' => 'b', 'blocking' => true]))->toBe('validation')
        ->and(ArtifactComment::query()->count())->toBe(0);
});

test('each step lands on the event feed without seat codes or text', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main, ['Security']);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    submitVerdict($codex, $security);
    reviewOk($main, 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'proceed', 'closing_note' => 'private note']);

    $events = reviewOk($main, 'list_events', ['event_types' => ['review.started', 'review.joined', 'review.submitted', 'review.closed']])['events'];

    expect(array_column($events, 'event_type'))->toBe(['review.started', 'review.joined', 'review.submitted', 'review.closed'])
        ->and(json_encode($events))->not->toContain($security['seat'], 'private note', 'My view', 'safe to ship');
});

test('a member checking status is recorded on the seats their connection holds', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);

    $this->travel(10)->minutes();
    $checkedAt = now()->utc()->format('Y-m-d\TH:i:s\Z');
    $seats = reviewOk($codex, 'review_status', ['review_id' => $security['review_id']])['seats'];

    expect($seats[0]['last_checked_in_at'])->toBe($checkedAt)
        ->and($seats[1]['last_checked_in_at'])->toBeNull();
});

/** Publishes a page version the way the Worker's version event reaches Artfct: the page serves it and the feed records it. */
function publishPageVersion(Team $team, int $version): void
{
    reviewedPage()->version = $version;

    DB::transaction(fn () => app(ArtifactEventFeed::class)->appendInCurrentTransaction(
        team: $team,
        eventId: (string) Str::uuid(),
        eventType: 'artifact.version_created',
        artifactId: REVIEWED_ARTIFACT_ID,
        actorId: null,
        payload: ['artifact_id' => REVIEWED_ARTIFACT_ID, 'version' => $version],
    ));
}

/** The text notices on a result, in order. */
function notices(array $result): array
{
    return collect($result['content'] ?? [])->pluck('text')->filter(fn (string $text): bool => str_starts_with($text, 'Your verdict is stale'))->values()->all();
}

test('a connection with a stale verdict gets a notice on an unrelated call, and the structured result is unchanged', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main, ['Security']);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    submitVerdict($codex, $security);
    $before = reviewCall($codex, 'get_connection', []);
    expect(notices($before))->toBe([]);

    publishPageVersion($this->team, 2);
    $after = reviewCall($codex, 'get_connection', []);

    expect(notices($after))->toHaveCount(1)
        ->and(notices($after)[0])->toContain('"Security"')
        ->and(notices($after)[0])->toContain($security['review_id'])
        ->and(notices($after)[0])->toContain('review_submit')
        ->and($after['structuredContent'])->toBe($before['structuredContent'])
        ->and(count($after['content']))->toBe(count($before['content']) + 1);
});

test('a connection with no seat gets no notice, and neither does a verdict on the current version', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main, ['Security']);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    submitVerdict($codex, $security);
    publishPageVersion($this->team, 2);

    expect(notices(reviewCall($main, 'get_connection', [])))->toBe([]);

    submitVerdict($codex, $security, 'approve', 2, 'fresh');
    expect(notices(reviewCall($codex, 'get_connection', [])))->toBe([]);
});

test('an error response gets no notice', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main, ['Security']);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    submitVerdict($codex, $security);
    publishPageVersion($this->team, 2);

    $result = reviewCall($codex, 'review_status', ['review_id' => 'rev_doesnotexist']);

    expect($result['isError'])->toBeTrue()
        ->and(notices($result))->toBe([]);
});

test('a closed review stops its notices', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main, ['Security']);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    submitVerdict($codex, $security);
    publishPageVersion($this->team, 2);
    expect(notices(reviewCall($codex, 'get_connection', [])))->toHaveCount(1);

    reviewOk($main, 'review_close', ['review_id' => $security['review_id'], 'outcome' => 'proceed']);

    expect(notices(reviewCall($codex, 'get_connection', [])))->toBe([]);
});

/*
 * RUB-716: the review card. Uses the fake Worker page and helpers above.
 */

/** @return array<string, array<string, mixed>> */
function reviewToolCatalog(array $session): array
{
    return collect(test()->flushHeaders()->withToken($session['token'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertOk()->json('result.tools'))->keyBy('name')->all();
}

test('review_start and review_status open the review card', function () {
    $session = reviewSession($this->team);
    $catalog = reviewToolCatalog($session);

    foreach (['review_start', 'review_status'] as $tool) {
        expect($catalog[$tool]['_meta']['ui']['resourceUri'] ?? null)->toBe('ui://artfct/review-card');
    }
});

test('the review card resource is served with the host origin, clipboard permission and no remote fonts', function () {
    $session = reviewSession($this->team);
    $origin = rtrim((string) config('app.url'), '/');

    $resource = test()->flushHeaders()->withToken($session['token'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => 'ui://artfct/review-card']])
        ->assertOk()
        ->assertJsonPath('result.contents.0.mimeType', 'text/html;profile=mcp-app')
        ->assertJsonPath('result.contents.0._meta.ui.domain', $origin)
        ->assertJsonPath('result.contents.0._meta.ui.csp.resourceDomains', [$origin])
        ->json('result.contents.0');

    expect($resource['text'])->toContain('Record outcome', 'Copy invite', 'review_status', 'refresh: true')
        ->not->toContain('fonts.bunny.net')
        ->and(json_encode($resource['_meta']['ui']['permissions'] ?? []))->toContain('clipboardWrite');
});

test('the card refresh does not count as the seat checking in, but an agent call does', function (bool $refresh, bool $checksIn) {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $codex = reviewSession($this->team);
    joinSeat($codex, $security);
    $joinedAt = now()->utc()->format('Y-m-d\TH:i:s\Z');

    $this->travel(10)->minutes();
    $checkedAt = now()->utc()->format('Y-m-d\TH:i:s\Z');
    $arguments = ['review_id' => $security['review_id']] + ($refresh ? ['refresh' => true] : []);
    reviewOk($codex, 'review_status', $arguments);

    $seat = reviewOk($codex, 'review_status', ['review_id' => $security['review_id'], 'refresh' => true])['seats'][0];
    $expected = $checksIn ? $checkedAt : $joinedAt;

    expect($seat['last_checked_in_at'])->toBe($expected);
})->with([
    'a card refresh leaves the check-in time alone' => [true, false],
    'an agent status call records the check-in' => [false, true],
]);

test('only the person who started the review can record the outcome from the card', function () {
    $main = reviewSession($this->team);
    [$security] = startReview($main);
    $teammate = reviewSession($this->team);

    expect(reviewOk($main, 'review_status', ['review_id' => $security['review_id']])['can_record_outcome'])->toBeTrue()
        ->and(reviewOk($teammate, 'review_status', ['review_id' => $security['review_id']])['can_record_outcome'])->toBeFalse();
});

test('the text fallback carries the same seats and invites as the card', function () {
    $main = reviewSession($this->team);
    $started = reviewCall($main, 'review_start', [
        'artifact_id' => REVIEWED_ARTIFACT_ID, 'question' => 'Is this safe to ship?', 'seats' => ['Security', 'Product'], 'idempotency_key' => 'fallback-1',
    ]);

    $text = json_decode($started['content'][0]['text'], true);

    expect($text)->toBe($started['structuredContent'])
        ->and($text['seats'][0]['label'])->toBe('Security')
        ->and($text['seats'][0]['invite'])->toContain('Join Artfct review '.$text['review_id'].', seat ');
});

test('the service refuses to find a review for someone outside the team, whatever the caller checked first', function () {
    $team = Team::factory()->create();
    $starter = memberOfTeam($team, TeamRole::Member);
    $outsider = User::factory()->create();
    $service = app(ReviewService::class);
    $review = $service->start($team, new ReviewActor($starter->id, "user:{$starter->id}"), new ArtifactSnapshot('rvw0000000a1b', 1), 'Ready?', ['Security'], 'k-find');

    expect(fn () => $service->find($team, new ReviewActor($outsider->id, "user:{$outsider->id}"), $review->public_id))
        ->toThrow(ReviewException::class, 'not a member');
});
