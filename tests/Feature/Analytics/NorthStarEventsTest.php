<?php

use App\Contracts\AnalyticsContract;
use App\Contracts\ArtifactDirectory;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Services\Analytics\FakeAnalytics;
use App\Services\Analytics\ProductAnalytics;
use App\Services\Artifacts\FakeArtifactDirectory;
use App\Services\Billing\FakeUsage;
use App\Services\Billing\UsageContract;
use App\Services\Search\SearchService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'analytics.enabled' => true,
        'analytics.api_key' => 'phc_test',
        'analytics.environment' => 'local',
        'indexing.enabled' => true,
    ]);

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $analytics->reset();
});

test('B2 artifact_shared fires on web sharing update with source=web', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'share-analytics']);
    $owner = memberOfTeam($team, TeamRole::Admin);
    $team->forceFill(['owner_user_id' => $owner->id])->save();

    /** @var FakeArtifactDirectory $directory */
    $directory = app(ArtifactDirectory::class);
    $directory->seedArtifact([
        'id' => ARTIFACT_LINK_ID,
        'org_id' => $team->slug,
        'user_id' => (string) $owner->id,
        'owner_user_id' => (string) $owner->id,
        'title' => 'Share analytics',
        'sharing' => 'team',
        'can_change_sharing' => true,
        'content_hash' => md5(ARTIFACT_LINK_ID),
        'created_at' => now()->toIso8601String(),
        'revoked_at' => null,
        'provenance' => ['agent' => null, 'repo_url' => null, 'commit_sha' => null],
    ]);

    test()->actingAs($owner)
        ->patch('/a/'.ARTIFACT_LINK_ID.'/sharing', ['sharing' => 'public'])
        ->assertRedirect('/a/'.ARTIFACT_LINK_ID);

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $events = $analytics->eventsNamed(ProductAnalytics::ARTIFACT_SHARED);

    expect($events)->toHaveCount(1)
        ->and($events[0]['properties']['source'])->toBe('web')
        ->and($events[0]['properties']['team_slug'])->toBe('share-analytics')
        ->and($events[0]['properties']['actor_is_bot'])->toBeFalse()
        ->and($events[0]['properties'])->not->toHaveKey('html')
        ->and($events[0]['properties'])->not->toHaveKey('content')
        ->and($events[0]['distinct_id'])->toBe((string) $owner->id);
});

test('B3 artifact_searched fires from SearchService with query_length and source', function () {
    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'search-analytics']);
    $user = memberOfTeam($team, TeamRole::Member);
    $bot = User::factory()->create(['is_bot' => true]);
    $team->memberships()->create(['user_id' => $bot->id, 'role' => TeamRole::Member]);

    app(SearchService::class)->search(
        $team,
        'design partner',
        [],
        10,
        actor: (string) $bot->id,
        source: 'mcp',
    );

    app(SearchService::class)->search(
        $team,
        'web query',
        [],
        10,
        actor: (string) $user->id,
        source: 'web',
    );

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $events = $analytics->eventsNamed(ProductAnalytics::ARTIFACT_SEARCHED);

    expect($events)->toHaveCount(2);

    $mcp = collect($events)->first(fn (array $e): bool => $e['properties']['source'] === 'mcp');
    $web = collect($events)->first(fn (array $e): bool => $e['properties']['source'] === 'web');

    expect($mcp['properties']['query_length'])->toBe(mb_strlen('design partner'))
        ->and($mcp['properties']['result_count'])->toBe(0)
        ->and($mcp['properties']['actor_is_bot'])->toBeTrue()
        ->and($mcp['properties']['team_id'])->toBe($team->id)
        ->and($mcp['properties'])->not->toHaveKey('query')
        ->and($web['properties']['actor_is_bot'])->toBeFalse()
        ->and($web['properties']['source'])->toBe('web');
});

test('B1 artifact_shared fires on real deploy_artifact MCP success path', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'mcp-share']);
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>Analytics share</title><p>Hi</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0], 200),
        'worker.test/v1/artifacts' => Http::response([
            'id' => ARTIFACT_LINK_ID,
            'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID,
            'tier' => 'secure',
            'version' => 1,
            'missing_files' => [$sha],
            'sharing' => 'team',
        ], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html]],
    ])->assertOk()->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID);

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $events = $analytics->eventsNamed(ProductAnalytics::ARTIFACT_SHARED);

    expect($events)->toHaveCount(1)
        ->and($events[0]['properties']['source'])->toBe('mcp')
        ->and($events[0]['properties']['team_slug'])->toBe('mcp-share')
        ->and($events[0]['properties']['artifact_id'])->toBe(ARTIFACT_LINK_ID)
        ->and($events[0]['properties'])->not->toHaveKey('html')
        ->and($events[0]['properties'])->not->toHaveKey('content');
});

test('artifact_created fires on first deploy with is_first_artifact true and source mcp', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'create-first']);
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>First create</title><p>Hi</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0], 200),
        'worker.test/v1/artifacts' => Http::response([
            'id' => ARTIFACT_LINK_ID,
            'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID,
            'tier' => 'secure',
            'version' => 1,
            'missing_files' => [$sha],
            'sharing' => 'team',
        ], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html]],
    ])->assertOk()->assertJsonPath('result.structuredContent.created', true);

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $events = $analytics->eventsNamed(ProductAnalytics::ARTIFACT_CREATED);

    expect($events)->toHaveCount(1)
        ->and($events[0]['properties']['source'])->toBe('mcp')
        ->and($events[0]['properties']['is_first_artifact'])->toBeTrue()
        ->and($events[0]['properties']['artifact_id'])->toBe(ARTIFACT_LINK_ID)
        ->and($events[0]['properties']['team_slug'])->toBe('create-first')
        ->and($events[0]['properties'])->not->toHaveKey('html')
        ->and($events[0]['properties'])->not->toHaveKey('content')
        ->and($events[0]['groups'])->toHaveKey('team', 'create-first');
});

test('artifact_created sets is_first_artifact false for a subsequent workspace create', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'create-second']);
    $token = remoteMcpToken($team);
    $firstId = 'aaaaaaaaaaaaa';
    $secondId = 'bbbbbbbbbbbbb';
    $html1 = '<!doctype html><title>One</title><p>1</p>';
    $html2 = '<!doctype html><title>Two</title><p>2</p>';
    $sha1 = hash('sha256', $html1);
    $sha2 = hash('sha256', $html2);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0], 200),
        'worker.test/v1/artifacts' => Http::sequence()
            ->push([
                'id' => $firstId,
                'url' => 'https://worker.test/p/'.$firstId,
                'tier' => 'secure',
                'version' => 1,
                'missing_files' => [$sha1],
                'sharing' => 'team',
            ], 201)
            ->push([
                'id' => $secondId,
                'url' => 'https://worker.test/p/'.$secondId,
                'tier' => 'secure',
                'version' => 1,
                'missing_files' => [$sha2],
                'sharing' => 'team',
            ], 201),
        'worker.test/v1/artifacts/*/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html1]],
    ])->assertOk();

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html2]],
    ])->assertOk();

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $events = $analytics->eventsNamed(ProductAnalytics::ARTIFACT_CREATED);

    expect($events)->toHaveCount(2)
        ->and($events[0]['properties']['is_first_artifact'])->toBeTrue()
        ->and($events[0]['properties']['artifact_id'])->toBe($firstId)
        ->and($events[1]['properties']['is_first_artifact'])->toBeFalse()
        ->and($events[1]['properties']['artifact_id'])->toBe($secondId)
        ->and($events[1]['properties']['source'])->toBe('mcp');
});

test('artifact_created uses artfct-pstack source when deploy_artifact passes the marker', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'pstack-source']);
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>Pstack</title><p>Hi</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0], 200),
        'worker.test/v1/artifacts' => Http::response([
            'id' => ARTIFACT_LINK_ID,
            'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID,
            'tier' => 'secure',
            'version' => 1,
            'missing_files' => [$sha],
            'sharing' => 'team',
        ], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'html' => $html,
                'source' => 'artfct-pstack',
            ],
        ],
    ])->assertOk()->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID);

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $created = $analytics->eventsNamed(ProductAnalytics::ARTIFACT_CREATED);
    $shared = $analytics->eventsNamed(ProductAnalytics::ARTIFACT_SHARED);

    expect($created)->toHaveCount(1)
        ->and($created[0]['properties']['source'])->toBe('artfct-pstack')
        ->and($created[0]['properties']['publisher'])->toBe('artfct-pstack')
        ->and($created[0]['properties']['is_first_artifact'])->toBeTrue()
        ->and($shared)->toHaveCount(1)
        ->and($shared[0]['properties']['source'])->toBe('mcp')
        ->and($shared[0]['properties']['publisher'])->toBe('artfct-pstack');
});

test('identical-content create (Worker 201 twice, same id) emits artifact_created once', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'identical-create']);
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>Same</title><p>Hi</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0], 200),
        'worker.test/v1/artifacts' => Http::sequence()
            ->push([
                'id' => ARTIFACT_LINK_ID,
                'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID,
                'tier' => 'secure',
                'version' => 1,
                'missing_files' => [$sha],
                'sharing' => 'team',
            ], 201)
            ->push([
                'id' => ARTIFACT_LINK_ID,
                'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID,
                'tier' => 'secure',
                'version' => 1,
                'missing_files' => [],
                'sharing' => 'team',
            ], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html]],
    ])->assertOk()->assertJsonPath('result.structuredContent.created', true);

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html]],
    ])->assertOk()->assertJsonPath('result.structuredContent.created', true);

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $created = $analytics->eventsNamed(ProductAnalytics::ARTIFACT_CREATED);
    $shared = $analytics->eventsNamed(ProductAnalytics::ARTIFACT_SHARED);

    expect($created)->toHaveCount(1)
        ->and($created[0]['properties']['artifact_id'])->toBe(ARTIFACT_LINK_ID)
        ->and($shared)->toHaveCount(2)
        ->and($shared[0]['properties']['source'])->toBe('mcp')
        ->and($shared[1]['properties']['source'])->toBe('mcp');
});

test('version publish does not emit artifact_created', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'version-no-create']);
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>Version</title><p>v2</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 1], 200),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/versions' => Http::response([
            'id' => ARTIFACT_LINK_ID,
            'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID,
            'tier' => 'secure',
            'version' => 2,
            'created' => true,
            'missing_files' => [$sha],
            'sharing' => 'team',
        ], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'html' => $html,
                'artifact_id' => ARTIFACT_LINK_ID,
            ],
        ],
    ])->assertOk()->assertJsonPath('result.structuredContent.created', false);

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);

    expect($analytics->eventsNamed(ProductAnalytics::ARTIFACT_CREATED))->toBeEmpty()
        ->and($analytics->eventsNamed(ProductAnalytics::ARTIFACT_SHARED))->toHaveCount(1)
        ->and($analytics->eventsNamed(ProductAnalytics::ARTIFACT_SHARED)[0]['properties']['created'])->toBeFalse();
});

test('deploy_artifact rejects an unknown source marker', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'bad-source']);
    $token = remoteMcpToken($team);
    app()->bind(UsageContract::class, FakeUsage::class);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'html' => '<!doctype html><title>No</title><p>x</p>',
                'source' => 'cli',
            ],
        ],
    ])->assertOk();

    expect($response->json('result.isError'))->toBeTrue();

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    expect($analytics->eventsNamed(ProductAnalytics::ARTIFACT_CREATED))->toBeEmpty();
});

test('artifact_created capture failure does not break deploy_artifact', function () {
    configureArtifactLinks();

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $analytics->throwOnCapture = true;

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'create-safe']);
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>Safe</title><p>Hi</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0], 200),
        'worker.test/v1/artifacts' => Http::response([
            'id' => ARTIFACT_LINK_ID,
            'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID,
            'tier' => 'secure',
            'version' => 1,
            'missing_files' => [$sha],
            'sharing' => 'team',
        ], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html]],
    ])->assertOk()->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID);

    expect($analytics->eventsNamed(ProductAnalytics::ARTIFACT_CREATED))->toBeEmpty();
});
