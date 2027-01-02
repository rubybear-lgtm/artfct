<?php

use App\Contracts\ArtifactContentSource;
use App\Contracts\ArtifactDirectory;
use App\Enums\AuditEventType;
use App\Enums\FeatureReleaseState;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Mcp\Support\ArtifactGuidance;
use App\Mcp\Support\McpTimestamp;
use App\Models\AuditEvent;
use App\Models\Collection;
use App\Models\CollectionArtifact;
use App\Models\FeatureRelease;
use App\Models\McpActivity;
use App\Models\McpConnection;
use App\Models\Team;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\Artifacts\FakeArtifactDirectory;
use App\Services\Auth\OrgJwtService;
use App\Services\Billing\FakeUsage;
use App\Services\Billing\RealUsage;
use App\Services\Billing\UsageContract;
use App\Services\FeatureFlags;
use App\Services\Templates\TemplateFeatures;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/*
 * Following an artifact `view_url` the way a browser would is the only way to
 * tell a link that works from one that merely looks right — which is exactly
 * what a string-prefix assertion could not do.
 *
 * Dispatch is by origin, because the origin is what decides which server
 * actually answers. A URL on the Worker's public origin is a real HTTP fetch
 * (through the app's HTTP client, so a fake stands in for the Worker), and the
 * Worker is the only server that can serve a KV artifact. A URL on the app's
 * own origin is dispatched through the app's router, so the open route's
 * authorization, tier resolution and token minting all actually run. An
 * unknown origin is refused rather than guessed at. The fragment is never sent
 * — no browser sends one — so the follow exercises the server's half of the
 * link and the test decrypts the rest.
 *
 * @return array{url: string, dispatched_to: string, status: int, body: string, location: string|null}
 */
function followArtifactViewUrl(string $viewUrl, ?User $as = null): array
{
    $host = (string) parse_url($viewUrl, PHP_URL_HOST);
    $workerHost = parse_url((string) config('services.worker.base_url'), PHP_URL_HOST);
    $appHost = parse_url(route('artifacts.show', ['artifactId' => 'artifact']), PHP_URL_HOST);

    if (is_string($workerHost) && $host === $workerHost) {
        $response = Http::get($viewUrl);

        return [
            'url' => $viewUrl,
            'dispatched_to' => 'worker',
            'status' => $response->status(),
            'body' => (string) $response->body(),
            'location' => null,
        ];
    }

    if ($host !== $appHost) {
        throw new RuntimeException("Refusing to follow a view_url on an unknown origin ({$host}).");
    }

    $path = (string) parse_url($viewUrl, PHP_URL_PATH);
    $query = (string) parse_url($viewUrl, PHP_URL_QUERY);
    $response = ($as !== null ? test()->actingAs($as) : test())
        ->get($path.($query === '' ? '' : '?'.$query));

    return [
        'url' => $viewUrl,
        'dispatched_to' => 'app',
        'status' => $response->getStatusCode(),
        'body' => (string) $response->getContent(),
        'location' => $response->headers->get('Location'),
    ];
}

test('serves the native Streamable HTTP MCP transport with bearer authentication', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $initialize = $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json, text/event-stream',
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'remote-test', 'version' => '1.0.0'],
            'capabilities' => [],
        ],
    ]);

    $initialize->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertHeader('MCP-Session-Id')
        ->assertJsonPath('result.protocolVersion', '2025-11-25')
        ->assertJsonPath('result.serverInfo.name', 'artfct')
        ->assertJsonPath('result.serverInfo.version', '1.3.1')
        ->assertJsonPath('result.capabilities.tools.listChanged', false)
        ->assertJsonPath('result.instructions', ArtifactGuidance::INSTRUCTIONS)
        ->assertJsonPath('result.capabilities.resources.listChanged', false);

    $extensions = $initialize->json('result.capabilities.extensions');
    expect($extensions['io.modelcontextprotocol/ui']['mimeTypes'])->toBe(['text/html;profile=mcp-app'])
        ->and($extensions['openai/mentions']['searchTool'])->toBe('search_artifact_mentions')
        ->and($extensions['openai/settings'])->toBe([
            'readTool' => 'read_plugin_settings',
            'updateTool' => 'update_plugin_settings',
        ]);

    expect(McpConnection::query()
        ->where('team_id', $team->id)
        ->where('client_name', 'remote-test')
        ->where('transport', 'streamable-http')
        ->exists())->toBeTrue();

    $sessionId = $initialize->headers->get('MCP-Session-Id');
    $response = $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk()
        ->assertJsonPath('result.tools.0.name', 'deploy_artifact')
        ->assertJsonPath('result.tools.1.name', 'edit_artifact')
        ->assertJsonPath('result.tools.2.name', 'search_artifacts')
        ->assertJsonPath('result.tools.3.name', 'get_connection')
        ->assertJsonPath('result.tools.0.title', 'Publish artifact')
        ->assertJsonPath('result.tools.2.title', 'Search artifacts')
        ->assertJsonPath('result.tools.0.annotations.title', 'Publish artifact')
        ->assertJsonPath('result.tools.2.annotations.title', 'Search artifacts')
        ->assertJsonPath('result.tools.2.annotations.readOnlyHint', true)
        ->assertJsonPath('result.tools.18.name', 'set_avatar')
        ->assertJsonPath('result.tools.19.name', 'set_preference')
        ->assertJsonPath('result.tools.20.name', 'record_onboarding_step')
        ->assertJsonPath('result.tools.21.name', 'browse_library')
        ->assertJsonPath('result.tools.22.name', 'read_plugin_settings')
        ->assertJsonPath('result.tools.23.name', 'update_plugin_settings')
        ->assertJsonPath('result.tools.24.name', 'search_artifact_mentions')
        ->assertJsonPath('result.tools.25.name', 'list_events')
        ->assertJsonPath('result.tools.26.name', 'review_start')
        ->assertJsonPath('result.tools.30.name', 'review_close')
        ->assertJsonMissingPath('result.tools.31')
        ->assertJsonPath('result.tools.0._meta.artfct.contractVersion', '1.0.0')
        ->assertJsonPath('result.tools.0._meta.artfct.requiredScopes.0', 'artifacts:deploy')
        ->assertJsonMissingPath('result.nextCursor');

    foreach ($response->json('result.tools') as $tool) {
        expect($tool['annotations']['title'] ?? null)->toBe($tool['title'] ?? 'missing');
    }

    expect(array_column($response->json('result.tools'), 'name'))
        ->toContain(
            'delete_artifact',
            'read_artifact',
            'get_guidance',
            'resolve_artifact_comment',
            'remove_collection_artifact',
            'delete_collection',
            'set_avatar',
            'set_preference',
            'record_onboarding_step',
        );
});

test('/mcp and /mcp/chatgpt list the same tools, inputs and hints for one workspace', function () {
    $team = Team::factory()->create();
    configureSigning(testSigningKey());
    $user = memberOfTeam($team, TeamRole::Admin);

    foreach (['artifact-db', TemplateFeatures::ARTIFACT_TEMPLATES] as $feature) {
        FeatureRelease::factory()->create([
            'key' => $feature,
            'state' => FeatureReleaseState::SelectedTeams,
            'selected_team_ids' => [$team->id],
        ]);
    }
    app(FeatureFlags::class)->flush();

    $list = function (string $path) use ($team, $user): array {
        $token = OrgJwtService::default()->mint($team, $user, TeamRole::Admin, resource: url($path))['token'];
        $tools = [];
        $cursor = null;

        do {
            $result = $this->flushHeaders()->withToken($token)->postJson($path, [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
                'params' => array_filter(['cursor' => $cursor]),
            ])->assertOk()->json('result');
            $tools = [...$tools, ...$result['tools']];
            $cursor = $result['nextCursor'] ?? null;
        } while ($cursor !== null);

        return collect($tools)->keyBy('name')->sortKeys()->all();
    };

    $claude = $list('/mcp');
    $chatGpt = $list('/mcp/chatgpt');

    expect($claude)->toHaveCount(46)->toHaveKeys(['edit_artifact', 'db_batch', 'list_templates', 'pull_template', 'list_events', 'handoff_open', 'handoff_claim', 'handoff_complete', 'handoff_takeover'])
        ->and(array_keys($chatGpt))->toBe(array_keys($claude));

    foreach ($claude as $name => $tool) {
        foreach (['title', 'description', 'inputSchema', 'annotations'] as $field) {
            expect($chatGpt[$name][$field])->toBe($tool[$field], "{$name}.{$field}");
        }

        foreach (['readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'] as $hint) {
            expect($tool['annotations'][$hint] ?? null)->toBeBool("{$name}.{$hint}");
        }
    }
});

/*
 * What a directory reviewer sees: a plain member of a team with no optional
 * features. The advertised core (publish, read, search, comment, delete) must
 * be there, and the optional database and template tools must not.
 */
test('a member of a team without optional features sees the core tools and none of the optional ones', function (string $path) {
    $team = Team::factory()->create();
    configureSigning(testSigningKey());
    $user = memberOfTeam($team, TeamRole::Member);
    $token = OrgJwtService::default()->mint($team, $user, TeamRole::Member, resource: url($path))['token'];
    $names = [];
    $cursor = null;

    do {
        $result = $this->withToken($token)->postJson($path, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => array_filter(['cursor' => $cursor]),
        ])->assertOk()->json('result');
        $names = [...$names, ...array_column($result['tools'], 'name')];
        $cursor = $result['nextCursor'] ?? null;
    } while ($cursor !== null);

    expect($names)->toHaveCount(31)
        ->toContain('get_connection', 'deploy_artifact', 'edit_artifact', 'read_artifact', 'search_artifacts', 'browse_library', 'add_artifact_comment', 'review_start', 'review_status', 'delete_artifact', 'list_events')
        ->and(array_filter($names, fn (string $name): bool => str_starts_with($name, 'db_') || str_starts_with($name, 'handoff_') || str_contains($name, 'template')))->toBe([]);
})->with(['/mcp', '/mcp/chatgpt']);

test('remote MCP negotiates supported protocol versions and falls back for unsupported ones', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-03-26'],
    ])->assertOk()->assertJsonPath('result.protocolVersion', '2025-03-26');

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2024-11-05'],
    ])->assertOk()->assertJsonPath('result.protocolVersion', '2025-11-25');

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2099-01-01'],
    ])->assertOk()->assertJsonPath('result.protocolVersion', '2025-11-25');
});

test('failed initialize responses do not emit an MCP-Session-Id header', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '1.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-11-25'],
    ])->assertOk()->assertJsonPath('error.code', -32600);

    expect($response->headers->has('MCP-Session-Id'))->toBeFalse();
});

test('stateless Streamable HTTP advertises POST-only session behavior', function () {
    $team = Team::factory()->create();
    remoteMcpToken($team);

    $this->get('/mcp')
        ->assertStatus(405)
        ->assertHeader('Allow', 'POST');

    $this->delete('/mcp')
        ->assertStatus(405)
        ->assertHeader('Allow', 'POST');
});

test('hosted MCP refuses a session presented with a different bearer credential', function () {
    $firstTeam = Team::factory()->create();
    $secondTeam = Team::factory()->create();
    configureSigning(testSigningKey());
    $firstToken = OrgJwtService::default()->mint(
        $firstTeam,
        memberOfTeam($firstTeam, TeamRole::Admin),
        TeamRole::Admin,
    )['token'];
    $secondToken = OrgJwtService::default()->mint(
        $secondTeam,
        memberOfTeam($secondTeam, TeamRole::Admin),
        TeamRole::Admin,
    )['token'];

    $firstInitialize = $this->withToken($firstToken)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['clientInfo' => ['name' => 'tenant-isolation-test']],
    ])->assertOk();
    $firstSessionId = $firstInitialize->headers->get('MCP-Session-Id');

    $secondResponse = $this->withHeaders([
        'Authorization' => 'Bearer '.$secondToken,
        'MCP-Session-Id' => $firstSessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => ['name' => 'get_connection', 'arguments' => []],
    ]);
    $secondResponse->assertStatus(404)
        ->assertJsonPath('error.code', -32001)
        ->assertJsonPath('error.data.artfct.errorCode', 'session_expired')
        ->assertJsonPath('error.data.artfct.retryable', false)
        ->assertJsonPath('error.data.artfct.nextAction', 'initialize');

    $secondInitialize = $this->withToken($secondToken)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-11-25'],
    ])->assertOk();

    $this->withHeaders([
        'Authorization' => 'Bearer '.$secondToken,
        'MCP-Session-Id' => $secondInitialize->headers->get('MCP-Session-Id'),
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 4,
        'method' => 'tools/call',
        'params' => ['name' => 'get_connection', 'arguments' => []],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.organization', $secondTeam->slug);
});

test('hosted MCP refuses a session from another connection in the same organization', function () {
    $team = Team::factory()->create();
    configureSigning(testSigningKey());
    $firstToken = OrgJwtService::default()->mint($team, memberOfTeam($team, TeamRole::Admin), TeamRole::Admin)['token'];
    $secondToken = OrgJwtService::default()->mint($team, memberOfTeam($team, TeamRole::Admin), TeamRole::Admin)['token'];

    $initialize = $this->withToken($firstToken)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['clientInfo' => ['name' => 'first-connection-test']],
    ])->assertOk();

    $this->withHeaders([
        'Authorization' => 'Bearer '.$secondToken,
        'MCP-Session-Id' => $initialize->headers->get('MCP-Session-Id'),
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => [],
    ])->assertStatus(404)
        ->assertJsonPath('error.code', -32001)
        ->assertJsonPath('error.data.artfct.errorCode', 'session_expired');
});

test('remote MCP sessions stay valid for 14 days after initialize', function () {
    $team = Team::factory()->create();
    configureSigning(testSigningKey());
    $user = memberOfTeam($team, TeamRole::Admin);
    // One credential for the whole test. A real client refreshes its access
    // token, and the refresh moves the same connection onto the new jti, so
    // the connection (and with it the session) is what has to last.
    $token = OrgJwtService::default()->mint($team, $user, TeamRole::Admin, 16 * 24 * 60 * 60)['token'];
    $freshToken = fn (): string => $token;

    $initialize = $this->withToken($freshToken())->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-11-25'],
    ])->assertOk();
    $sessionId = (string) $initialize->headers->get('MCP-Session-Id');

    $listTools = fn () => $this->withHeaders([
        'Authorization' => 'Bearer '.$freshToken(),
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => [],
    ]);

    $this->travel(13)->days();
    $listTools()->assertOk();

    $this->travel(2)->days();
    $listTools()->assertStatus(404)
        ->assertJsonPath('error.data.artfct.errorCode', 'session_expired');
});

test('remote MCP refuses an expired session with stable reinitialization guidance', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $initialize = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-11-25'],
    ])->assertOk();
    $sessionId = (string) $initialize->headers->get('MCP-Session-Id');
    Cache::forget('mcp-session:'.$sessionId);

    $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => [],
    ])->assertStatus(404)
        ->assertJsonPath('error.code', -32001)
        ->assertJsonPath('error.message', 'MCP session is invalid or expired. Initialize a new session and retry.')
        ->assertJsonPath('error.data.artfct.errorCode', 'session_expired')
        ->assertJsonPath('error.data.artfct.nextAction', 'initialize');
});

test('remote MCP rate limits each credential and returns retry guidance', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $jti = OrgJwtService::default()->verify($token)['jti'];
    RateLimiter::clear('mcp:'.$jti);
    RateLimiter::clear('mcp-org:'.$team->slug);
    config(['auth.mcp_throttle_per_minute' => 1]);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [],
    ];

    $this->withToken($token)->postJson('/mcp', $payload)->assertOk();

    $this->withToken($token)->postJson('/mcp', $payload)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertJsonPath('jsonrpc', '2.0')
        ->assertJsonPath('id', 1)
        ->assertJsonPath('error.code', -32029)
        ->assertJsonPath('error.data.artfct.errorCode', 'rate_limit')
        ->assertJsonPath('error.data.artfct.retryable', true)
        ->assertJsonPath('error.data.artfct.nextAction', 'retry_after');
});

test('remote MCP rate limits connections collectively within an organization', function () {
    $team = Team::factory()->create();
    configureSigning(testSigningKey());
    $firstToken = OrgJwtService::default()->mint($team, memberOfTeam($team, TeamRole::Admin), TeamRole::Admin)['token'];
    $secondToken = OrgJwtService::default()->mint($team, memberOfTeam($team, TeamRole::Admin), TeamRole::Admin)['token'];
    $firstJti = OrgJwtService::default()->verify($firstToken)['jti'];
    $secondJti = OrgJwtService::default()->verify($secondToken)['jti'];
    RateLimiter::clear('mcp-org:'.$team->slug);
    RateLimiter::clear('mcp:'.$firstJti);
    RateLimiter::clear('mcp:'.$secondJti);
    config(['auth.mcp_throttle_per_minute' => 1]);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [],
    ];

    $this->withToken($firstToken)->postJson('/mcp', $payload)->assertOk();
    $this->withToken($secondToken)->postJson('/mcp', $payload)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');
});

test('local MCP API calls share the organization and credential rate limits', function () {
    $team = Team::factory()->create(['plan' => Plan::Team]);
    $token = remoteMcpToken($team);
    $jti = OrgJwtService::default()->verify($token)['jti'];
    RateLimiter::clear('mcp:'.$jti);
    RateLimiter::clear('mcp-org:'.$team->slug);
    config(['auth.mcp_throttle_per_minute' => 1]);
    config(['indexing.enabled' => true]);

    $this->withToken($token)
        ->postJson('/api/search', ['query' => 'dashboard'])
        ->assertOk();

    $this->withToken($token)
        ->postJson('/api/search', ['query' => 'dashboard'])
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertJsonPath('errorCode', 'rate_limit')
        ->assertJsonPath('retryable', true)
        ->assertJsonPath('nextAction', 'retry_after');
});

test('rejects unauthenticated remote MCP requests with discovery guidance', function () {
    $response = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [],
    ])->assertUnauthorized();

    $response
        ->assertHeaderContains(
            'WWW-Authenticate',
            'resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"',
        )
        ->assertHeaderContains('Access-Control-Expose-Headers', 'WWW-Authenticate')
        ->assertJsonPath('error', 'Missing bearer token');
});

test('revoking a registered connection stops hosted MCP access immediately', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $registered = $this->withToken($token)->postJson('/api/mcp/connections', [
        'client_name' => 'hosted-client',
        'transport' => 'streamable-http',
    ])->assertCreated();

    McpConnection::query()
        ->where('public_id', $registered->json('connection_id'))
        ->update(['revoked_at' => now()]);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [],
    ])->assertUnauthorized()->assertJsonPath('error', 'MCP connection revoked');
});

test('an expired registered connection stops hosted MCP access immediately', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $registered = $this->withToken($token)->postJson('/api/mcp/connections', [
        'client_name' => 'expired-client',
        'transport' => 'streamable-http',
    ])->assertCreated();

    McpConnection::query()
        ->where('public_id', $registered->json('connection_id'))
        ->update(['expires_at' => now()->subMinute()]);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [],
    ])->assertUnauthorized()->assertJsonPath('error', 'MCP connection expired');
});

test('remote MCP tools honor bearer scopes', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team, TeamRole::Viewer);

    $response = $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => ['html' => '<h1>no</h1>'],
        ],
    ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.type', 'text');

    expect($response->json('result.content.0.text'))->toStartWith('insufficient_scope:');

    expect(McpActivity::query()
        ->where('team_id', $team->id)
        ->where('tool', 'deploy_artifact')
        ->where('outcome', 'denied')
        ->exists())->toBeTrue();
});

test('remote MCP can permanently delete an artifact with the destructive scope', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID => Http::response('', 204),
    ]);

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'delete_artifact',
            'arguments' => ['id' => ARTIFACT_LINK_ID],
        ],
    ])->assertOk();

    $response->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID)
        ->assertJsonPath('result.structuredContent.deleted', true);

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://worker.test/v1/artifacts/'.ARTIFACT_LINK_ID);

    expect(McpActivity::query()
        ->where('team_id', $team->id)
        ->where('tool', 'delete_artifact')
        ->where('outcome', 'success')
        ->exists())->toBeTrue();
});

test('remote MCP refuses destructive artifact deletion without the destructive scope', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team, TeamRole::Viewer);

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'delete_artifact',
            'arguments' => ['id' => 'artifact123'],
        ],
    ])->assertOk()
        ->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0.text'))->toStartWith('insufficient_scope:');
    Http::assertNothingSent();
    expect(McpActivity::query()
        ->where('team_id', $team->id)
        ->where('tool', 'delete_artifact')
        ->where('outcome', 'denied')
        ->exists())->toBeTrue();
});

test('remote tool failures expose stable safe error metadata', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => null]);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'get_artifact',
            'arguments' => ['id' => ARTIFACT_LINK_ID],
        ],
    ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'configuration_error')
        ->assertJsonPath('result.content.0._meta.artfct.retryable', false)
        // `nextAction` is conditional (`app/Mcp/Support/McpErrorResponse.php:23`
        // only sets it when there is guidance), so its absence has to be
        // asserted: otherwise a client cannot tell "no action available" from
        // "the server stopped sending the field", and a later change could
        // start emitting `nextAction: null` without any test noticing.
        ->assertJsonMissingPath('result.content.0._meta.artfct.nextAction');
});

test('an error that has guidance does send nextAction', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $jti = OrgJwtService::default()->verify($token)['jti'];
    RateLimiter::clear('mcp:'.$jti);
    RateLimiter::clear('mcp-org:'.$team->slug);
    config(['auth.mcp_throttle_per_minute' => 1]);

    $payload = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []];

    $this->withToken($token)->postJson('/mcp', $payload)->assertOk();

    // The positive half of the same contract: the field is absent when there is
    // nothing to suggest, and present when there is.
    $this->withToken($token)->postJson('/mcp', $payload)
        ->assertTooManyRequests()
        ->assertJsonPath('error.data.artfct.nextAction', 'retry_after');
});

test('hosted activity uses the client identity captured during initialize', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $initialize = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'fixture-agent', 'version' => '9.1'],
        ],
    ])->assertOk();

    $this->withToken($token)
        ->withHeader('MCP-Session-Id', $initialize->headers->get('MCP-Session-Id'))
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'get_connection', 'arguments' => []],
        ])->assertOk();

    expect(McpActivity::query()->latest('id')->value('client_name'))->toBe('fixture-agent');
    expect(McpActivity::query()->latest('id')->value('protocol_version'))->toBe('2025-11-25');
});

test('hosted initialize tolerates empty params', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => (object) [],
    ])->assertOk()->assertJsonMissingPath('error');
});

test('hosted MCP accepts cancellation notifications without a response body', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $initialize = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-11-25', 'clientInfo' => ['name' => 'fixture-agent', 'version' => '1']],
    ])->assertOk();

    $response = $this->withToken($token)
        ->withHeader('MCP-Session-Id', $initialize->headers->get('MCP-Session-Id'))
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'method' => 'notifications/cancelled',
            'params' => ['requestId' => 1, 'reason' => 'user cancelled'],
        ]);

    $response->assertStatus(202);
    expect($response->getContent())->toBe('');
});

test('compatibility failures identify client transport protocol version and remediation', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $initialize = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2024-11-05',
            'clientInfo' => ['name' => 'compatibility-fixture', 'version' => '1.0.0'],
        ],
    ])->assertOk();

    $this->withToken($token)
        ->withHeader('MCP-Session-Id', $initialize->headers->get('MCP-Session-Id'))
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => '<h1>failure</h1>']],
        ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.client', 'compatibility-fixture')
        ->assertJsonPath('result.content.0._meta.artfct.transport', 'streamable-http')
        ->assertJsonPath('result.content.0._meta.artfct.protocolVersion', '2024-11-05')
        ->assertJsonPath('result.content.0._meta.artfct.retryable', false)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'configuration_error');
});

test('remote usage returns customer-safe quota and render totals', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    /** @var FakeUsage $usage */
    $usage = app(UsageContract::class);
    $usage->setUsage($team->slug, storageBytes: 800, artifactsThisPeriod: 4, renderMinutesThisPeriod: 12);

    $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'get_usage',
            'arguments' => [],
        ],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.organization', $team->slug)
        ->assertJsonPath('result.structuredContent.organization_name', $team->name)
        ->assertJsonPath('result.structuredContent.period.name', 'current')
        ->assertJsonPath('result.structuredContent.period.starts_at', McpTimestamp::format(now()->startOfMonth()))
        ->assertJsonPath('result.structuredContent.period.resets_at', McpTimestamp::format(now()->startOfMonth()->addMonth()))
        ->assertJsonPath('result.structuredContent.storage.used_bytes', 800)
        ->assertJsonPath('result.structuredContent.artifacts.used', 4)
        ->assertJsonPath('result.structuredContent.render_minutes.used', 12)
        ->assertJsonPath('result.structuredContent.can_create', true);
});

test('remote artifact retrieval returns metadata without bundle content', function () {
    configureArtifactLinks();

    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID => Http::response([
            'id' => ARTIFACT_LINK_ID,
            'tier' => 'permanent',
            'entrypoint' => 'index.html',
            'created_at' => '2026-09-20T00:00:00Z',
            'expires_at' => null,
            'title' => 'A report',
            'description' => 'A safe summary',
        ], 200),
    ]);

    $response = $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'get_artifact',
            'arguments' => ['id' => ARTIFACT_LINK_ID],
        ],
    ])->assertOk();

    $response->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID)
        ->assertJsonPath('result.structuredContent.title', 'A report')
        ->assertJsonMissingPath('result.structuredContent.content')
        ->assertJsonMissingPath('result.structuredContent.html');

    Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), '/v1/artifacts/'.ARTIFACT_LINK_ID)
        && str_starts_with((string) $request->header('Authorization')[0], 'Bearer '));
});

test('remote collection listing is paginated and organization scoped', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $creator = memberOfTeam($team, TeamRole::Member);

    Collection::create([
        'team_id' => $team->id,
        'name' => 'Alpha reports',
        'description' => 'Approved reports',
        'canonical' => true,
        'created_by_user_id' => $creator->id,
    ]);
    Collection::create([
        'team_id' => $team->id,
        'name' => 'Beta reports',
        'created_by_user_id' => $creator->id,
    ]);

    $first = $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'list_collections',
            'arguments' => ['limit' => 1],
        ],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.collections.0.name', 'Alpha reports')
        ->assertJsonPath('result.structuredContent.collections.0.canonical', true)
        ->assertJsonMissingPath('result.structuredContent.collections.0.artifact_ids');

    $cursor = $first->json('result.structuredContent.next_cursor');
    expect($cursor)->toBeString()->not->toBeEmpty();

    $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => [
            'name' => 'list_collections',
            'arguments' => ['limit' => 1, 'cursor' => $cursor],
        ],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.collections.0.name', 'Beta reports')
        ->assertJsonPath('result.structuredContent.next_cursor', null);
});

test('collection mutations require the explicit write scope and stay organization scoped', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $created = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'create_collection',
            'arguments' => ['name' => 'Approved reports', 'description' => 'Curated output'],
        ],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.name', 'Approved reports')
        ->assertJsonPath('result.structuredContent.artifact_count', 0);

    $collectionId = $created->json('result.structuredContent.id');
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts/artifact123' => Http::response(['id' => 'artifact123', 'tier' => 'secure'], 200),
        'worker.test/v1/artifacts/ghost123' => Http::response(['error' => ['code' => 'artifact_not_found']], 404),
    ]);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 4,
        'method' => 'tools/call',
        'params' => [
            'name' => 'add_collection_artifact',
            'arguments' => ['collection_id' => $collectionId, 'artifact_id' => 'ghost123'],
        ],
    ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'artifact_not_found');
    expect(CollectionArtifact::query()->where('artifact_id', 'ghost123')->exists())->toBeFalse();

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => [
            'name' => 'add_collection_artifact',
            'arguments' => ['collection_id' => $collectionId, 'artifact_id' => 'artifact123'],
        ],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.collection_id', $collectionId)
        ->assertJsonPath('result.structuredContent.artifact_id', 'artifact123');

    expect(CollectionArtifact::query()
        ->where('collection_id', $collectionId)
        ->where('artifact_id', 'artifact123')
        ->exists())->toBeTrue();

    $viewerToken = remoteMcpToken($team, TeamRole::Viewer);
    $response = $this->withToken($viewerToken)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/call',
        'params' => [
            'name' => 'create_collection',
            'arguments' => ['name' => 'Not allowed'],
        ],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0.text'))->toStartWith('insufficient_scope:');

    expect(McpActivity::query()
        ->where('team_id', $team->id)
        ->where('tool', 'create_collection')
        ->where('outcome', 'denied')
        ->exists())->toBeTrue();
});

test('deploy_artifact can add a new artifact to a collection by name in one call', function () {
    configureArtifactLinks();
    configureSigning(testSigningKey());

    $team = Team::factory()->create();
    $user = memberOfTeam($team, TeamRole::Admin);
    $collection = Collection::factory()->create(['team_id' => $team->id, 'name' => 'Launch', 'created_by_user_id' => $user->id]);
    $token = OrgJwtService::default()->mint($team, $user, TeamRole::Admin)['token'];
    $html = '<!doctype html><title>Launch brief</title><p>Summary</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0], 200),
        'worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID, 'tier' => 'secure', 'missing_files' => [$sha]], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'html' => $html,
            'collection' => 'Launch',
        ]],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID)
        ->assertJsonPath('result.structuredContent.collection_id', $collection->id)
        ->assertJsonPath('result.structuredContent.collection', 'Launch');

    expect(CollectionArtifact::query()
        ->where('collection_id', $collection->id)
        ->where('artifact_id', ARTIFACT_LINK_ID)
        ->exists())->toBeTrue();
});

test('deploy_artifact refuses an unknown collection before contacting the Worker', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake();
    app()->bind(UsageContract::class, FakeUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'html' => '<p>x</p>',
            'collection' => 'Missing',
        ]],
    ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'collection_not_found');

    Http::assertNothingSent();
});

test('deploy_artifact with collection requires collections:write', function () {
    configureSigning(testSigningKey());

    $team = Team::factory()->create();
    $user = memberOfTeam($team, TeamRole::Member);
    Collection::factory()->create(['team_id' => $team->id, 'name' => 'Launch', 'created_by_user_id' => $user->id]);
    $token = OrgJwtService::default()->mint($team, $user, TeamRole::Member, scopes: ['artifacts:deploy'])['token'];
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake();
    app()->bind(UsageContract::class, FakeUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'html' => '<p>x</p>',
            'collection' => 'Launch',
        ]],
    ])->assertOk()
        ->assertJsonPath('result.isError', true);

    expect(McpActivity::query()->where('team_id', $team->id)->where('tool', 'deploy_artifact')->where('outcome', 'denied')->exists())->toBeTrue();
    Http::assertNothingSent();
});

test('add_collection_artifact accepts a collection name', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $collection = Collection::factory()->create(['team_id' => $team->id, 'name' => 'Launch']);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts/artifact123' => Http::response(['id' => 'artifact123', 'tier' => 'secure'], 200),
    ]);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'add_collection_artifact',
            'arguments' => ['collection' => 'Launch', 'artifact_id' => 'artifact123'],
        ],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.collection_id', $collection->id)
        ->assertJsonPath('result.structuredContent.collection', 'Launch')
        ->assertJsonPath('result.structuredContent.artifact_id', 'artifact123');

    expect(CollectionArtifact::query()
        ->where('collection_id', $collection->id)
        ->where('artifact_id', 'artifact123')
        ->exists())->toBeTrue();
});

test('deploy_artifact publishes a permanent org artifact in two steps', function () {
    configureArtifactLinks();

    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>Q3 report</title><p>Summary</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0], 200),
        'worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID, 'tier' => 'secure', 'missing_files' => [$sha]], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html]],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID)
        ->assertJsonMissingPath('result.structuredContent.tier')
        ->assertJsonPath('result.structuredContent.sharing', 'team')
        ->assertJsonPath('result.structuredContent.title', 'Q3 report')
        ->assertJsonPath('result.structuredContent.organization', $team->slug)
        ->assertJsonPath('result.structuredContent.organization_name', $team->name)
        ->assertJsonMissingPath('result.structuredContent.warnings');

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && str_ends_with((string) $request->url(), '/v1/artifacts')
        && $request['mode'] === 'permanent'
        && $request['manifest']['files'][0]['sha256'] === $sha
        && ! isset($request['body_ciphertext_b64']));
    Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
        && str_ends_with((string) $request->url(), '/v1/artifacts/'.ARTIFACT_LINK_ID."/files/{$sha}")
        && $request->body() === $html);
});

test('deploy_artifact warns when single-file html contains an inline script', function () {
    configureArtifactLinks();

    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>Interactive</title><div id="x"></div><script>document.getElementById("x").textContent="hi"</script>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0], 200),
        'worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID, 'tier' => 'secure', 'missing_files' => [$sha]], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html]],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID);

    expect($response->json('result.isError'))->not->toBeTrue();

    $warnings = $response->json('result.structuredContent.warnings');
    expect($warnings)->toBeArray()->toHaveCount(1)
        ->and($warnings[0])->toContain('Inline `<script>`')
        ->and($warnings[0])->toContain('app.js')
        ->and($warnings[0])->toContain('get_guidance');
});

test('deploy_artifact does not warn when scripts are separate bundle files', function () {
    configureArtifactLinks();

    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $page = '<!doctype html><title>Bundle</title><div id="x"></div><script src="app.js"></script>';
    $js = 'document.getElementById("x").textContent="hi"';
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts' => Http::response([
            'id' => ARTIFACT_LINK_ID,
            'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID,
            'tier' => 'secure',
            'missing_files' => [hash('sha256', $page), hash('sha256', $js)],
        ], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['files' => [
            ['path' => 'index.html', 'content' => $page],
            ['path' => 'app.js', 'content' => $js],
        ]]],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID)
        ->assertJsonMissingPath('result.structuredContent.warnings');
});

test('deploy_artifact publishes a multi-file bundle and uploads every missing file', function () {
    configureArtifactLinks();

    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $page = '<!doctype html><title>Bundle</title><link rel="stylesheet" href="assets/app.css">';
    $css = 'body{color:#701a24}';
    $png = "\x89PNG\r\n\x1a\n\x00\xff";
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID, 'tier' => 'secure', 'missing_files' => [hash('sha256', $page), hash('sha256', $css), hash('sha256', $png)]], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['files' => [
            ['path' => 'index.html', 'content' => $page],
            ['path' => 'assets/app.css', 'content' => $css],
            ['path' => 'assets/logo.png', 'content' => base64_encode($png), 'encoding' => 'base64'],
        ]]],
    ])->assertOk()
        ->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID)
        ->assertJsonPath('result.structuredContent.title', 'Bundle');

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && str_ends_with((string) $request->url(), '/v1/artifacts')
        && $request['manifest']['entrypoint'] === 'index.html'
        && collect($request['manifest']['files'])->pluck('path')->all() === ['index.html', 'assets/app.css', 'assets/logo.png']
        && collect($request['manifest']['files'])->firstWhere('path', 'assets/logo.png')['content_type'] === 'image/png'
        && collect($request['manifest']['files'])->firstWhere('path', 'assets/logo.png')['size_bytes'] === strlen($png));
    Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
        && str_ends_with((string) $request->url(), '/files/'.hash('sha256', $png))
        && $request->body() === $png);
    Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
        && str_ends_with((string) $request->url(), '/files/'.hash('sha256', $css))
        && $request->body() === $css);
    Http::assertSentCount(4);
});

test('deploy_artifact uploads only the files the Worker is missing', function () {
    configureArtifactLinks();

    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $css = 'a{color:red}';
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID, 'tier' => 'secure', 'missing_files' => [hash('sha256', $css)]], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['entrypoint' => 'home.html', 'files' => [
            ['path' => 'home.html', 'content' => '<p>home</p>'],
            ['path' => 'a.css', 'content' => $css],
            ['path' => 'b.css', 'content' => $css],
        ]]],
    ])->assertOk()->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID);

    Http::assertSentCount(2);
});

test('deploy_artifact refuses invalid bundles before contacting the Worker', function (array $arguments, string $message) {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake();
    app()->bind(UsageContract::class, FakeUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => $arguments],
    ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'invalid_request')
        ->assertJsonFragment(['text' => $message]);

    Http::assertNothingSent();
})->with([
    'both html and files' => [['html' => '<p>x</p>', 'files' => [['path' => 'index.html', 'content' => 'x']]], 'Provide either `html` (one document) or `files` (a bundle), not both and not neither.'],
    'neither html nor files' => [[], 'Provide either `html` (one document) or `files` (a bundle), not both and not neither.'],
    'traversal path' => [['files' => [['path' => 'index.html', 'content' => 'x'], ['path' => '../secret', 'content' => 'x']]], 'Invalid file path [../secret]: use a relative path without a leading slash, `..`, empty segments, backslashes or colons.'],
    'absolute path' => [['files' => [['path' => '/index.html', 'content' => 'x']]], 'Invalid file path [/index.html]: use a relative path without a leading slash, `..`, empty segments, backslashes or colons.'],
    'duplicate path' => [['files' => [['path' => 'index.html', 'content' => 'x'], ['path' => 'index.html', 'content' => 'y']]], 'Duplicate file path [index.html].'],
    'missing entrypoint' => [['files' => [['path' => 'page.html', 'content' => 'x']]], 'The entrypoint [index.html] must be one of the files in the bundle.'],
    'bad base64' => [['files' => [['path' => 'index.html', 'content' => '***', 'encoding' => 'base64']]], 'File [index.html] is not valid base64.'],
]);

test('deploy_artifact skips the upload when the Worker already has the content', function () {
    configureArtifactLinks();

    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake(['worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID, 'tier' => 'secure', 'missing_files' => []], 200)]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => '<p>same</p>', 'tier' => 'public']],
    ])->assertOk()->assertJsonPath('result.structuredContent.id', ARTIFACT_LINK_ID);

    Http::assertNotSent(fn ($request): bool => $request->method() === 'PUT');
});

test('deploy_artifact hands a secure artifact the apps own open route', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'rub-367-org']);
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>Signed report</title><p>Summary</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID, 'tier' => 'secure', 'missing_files' => [$sha]], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html]],
    ])->assertOk();

    expect($response->json('result.isError'))->toBeFalse()
        // Neither the Worker's raw `/p/{id}` URL — what a browser cannot present
        // a credential to — nor a minted token is handed to the agent. (Matched
        // on the host, not the full URL: the transport escapes the slashes, so
        // a full-URL `toContain` could never fail.)
        ->and($response->getContent())->not->toContain('worker.test')
        ->and($response->getContent())->not->toContain('token=')
        // The field is `view_url`, not `url`: one name for one meaning, shared
        // with the local server (`tests/Fixtures/artifact-view-link-contract.json`).
        ->and($response->json('result.structuredContent.url'))->toBeNull();

    // The link addresses the app's own open route for the credential's
    // workspace. What that route *does* when a person follows it — authorize
    // the viewer, resolve the tier, mint a link bound to this artifact, refuse
    // an outsider and a guest — is proved by behaviour in `a secure view_url
    // from the workspace tools opens for a member and is refused for everyone
    // else`, which follows this very URL. The string could not establish any of
    // it, and a string assertion is exactly what let `deploy_to_canvas`'s dead
    // link pass review.
    expect($response->json('result.structuredContent.organization'))->toBe($team->slug);

    expect(AuditEvent::query()
        ->where('team_id', $team->id)
        ->where('event_type', AuditEventType::ArtifactDeployed)
        ->where('actor', (string) OrgJwtService::default()->verify($token)['user_id'])
        ->where('target', 'artifact:'.ARTIFACT_LINK_ID)
        ->where('outcome', 'success')
        ->exists())->toBeTrue();
});

test('deploy_artifact hands a public artifact the one short link without a token', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'rub-367-public']);
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>Public report</title><p>Summary</p>';
    $sha = hash('sha256', $html);
    config([
        'services.worker.base_url' => 'https://worker.test',
        'app.public_base_url' => 'https://artfct.dev',
    ]);
    // The Worker's own public base is deliberately neither the API host nor the
    // app's configured public base, so this asserts *which* URL the tool
    // returned rather than a value all three happen to agree on.
    Http::fake([
        'worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://staging.artfct.dev/p/'.ARTIFACT_LINK_ID, 'tier' => 'public', 'missing_files' => [$sha]], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html, 'tier' => 'public']],
    ])->assertOk();

    // A public artifact opens through the app's one short link, which renders
    // it for anyone without a credential: the Worker's own public base is not
    // guessed and no token is minted for the agent.
    expect($response->json('result.structuredContent.view_url'))
        ->toBe(route('artifacts.show', ['artifactId' => ARTIFACT_LINK_ID]))
        ->and($response->json('result.structuredContent.view_url'))->not->toContain('worker.test')
        ->and($response->json('result.structuredContent.view_url'))->not->toContain('staging.artfct.dev')
        ->and($response->getContent())->not->toContain('token=')
        ->and($response->json('result.structuredContent.sharing'))->toBe('public')
        ->and($response->json('result.structuredContent'))->not->toHaveKey('tier');
});

test('get_artifact hands a secure artifact the apps own open route', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'rub-367-fetch']);
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID => Http::response([
            'id' => ARTIFACT_LINK_ID,
            'tier' => 'secure',
            'entrypoint' => 'index.html',
            'created_at' => '2026-09-20T00:00:00Z',
            'expires_at' => null,
            'title' => 'A report',
            'description' => 'A safe summary',
        ], 200),
    ]);

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'get_artifact', 'arguments' => ['id' => ARTIFACT_LINK_ID]],
    ])->assertOk();

    expect($response->getContent())->not->toContain('worker.test')
        ->and($response->getContent())->not->toContain('token=');

    // The URL is the app's own open route — the behaviour of which, including
    // the artifact-bound token it mints on the click, `a secure view_url from
    // the workspace tools opens for a member and is refused for everyone else`
    // proves by following it.
    expect($response->json('result.structuredContent.url'))->toBeNull();
});

/*
 * The workspace tools hand back the app's open route, so "the link works" is a
 * claim about what that route does when a person clicks it: authorize the
 * viewer, resolve the tier, mint a token bound to that artifact, and refuse
 * everyone else. The URL string can establish none of that — and it is exactly
 * the string assertion that let `deploy_to_canvas`'s dead link pass review — so
 * this follows the link the returned view_url actually names.
 */
test('a secure view_url from the workspace tools opens for a member and is refused for everyone else', function (string $tool) {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'rub-367-open']);
    $otherTeam = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'rub-367-elsewhere']);
    $token = remoteMcpToken($team);
    $member = memberOfTeam($team, TeamRole::Member);
    $outsider = memberOfTeam($otherTeam, TeamRole::Member);
    $html = '<!doctype html><title>Signed report</title><p>Summary</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);

    if ($tool === 'deploy_artifact') {
        Http::fake([
            'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0], 200),
            'worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID, 'tier' => 'secure', 'missing_files' => [$sha]], 201),
            'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
        ]);
    } else {
        Http::fake([
            'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID => Http::response([
                'id' => ARTIFACT_LINK_ID, 'tier' => 'secure', 'entrypoint' => 'index.html',
                'created_at' => '2026-09-20T00:00:00Z', 'expires_at' => null,
                'title' => 'Signed report', 'description' => 'A safe summary',
            ], 200),
        ]);
    }

    app()->bind(UsageContract::class, FakeUsage::class);

    // A workspace artifact lives in D1, which is what the viewer reads. The
    // fake serves globally, so a subclass pins it to this org: another
    // workspace's member must not resolve it.
    $directory = new class extends FakeArtifactDirectory
    {
        public function getArtifact(string $orgSlug, string $artifactId): ?array
        {
            return $orgSlug === 'rub-367-open' ? parent::getArtifact($orgSlug, $artifactId) : null;
        }
    };
    $directory->seedArtifact([
        'id' => ARTIFACT_LINK_ID,
        'org_id' => $team->slug,
        'user_id' => $member->id,
        'title' => 'Signed report',
        'description' => 'A safe summary',
        'content_hash' => md5(ARTIFACT_LINK_ID),
        'created_at' => now()->toIso8601String(),
        'revoked_at' => null,
        'sharing' => 'team',
        'provenance' => ['agent' => 'cursor', 'repo_url' => null, 'commit_sha' => null],
    ]);
    app()->instance(ArtifactDirectory::class, $directory);

    /** @var FakeArtifactContentSource $content */
    $content = app(ArtifactContentSource::class);
    $content->seed($team->slug, ARTIFACT_LINK_ID, $html, ['agent' => 'cursor', 'repo_url' => null, 'commit_sha' => null], 'secure');

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => $tool === 'deploy_artifact'
            ? ['name' => $tool, 'arguments' => ['html' => $html, 'tier' => 'secure']]
            : ['name' => $tool, 'arguments' => ['id' => ARTIFACT_LINK_ID]],
    ])->assertOk();

    $viewUrl = (string) $response->json('result.structuredContent.view_url');

    // Shape that is genuinely the contract: the link is the app's route for the
    // caller's workspace, and it carries no credential — the token is minted
    // per click, for the viewer, and never handed to the agent.
    expect($viewUrl)->toBe(route('artifacts.show', ['artifactId' => ARTIFACT_LINK_ID]))
        ->and($viewUrl)->not->toContain('token=');

    // No session: refused, and nothing is minted for an anonymous reader.
    $anonymous = followArtifactViewUrl($viewUrl);

    expect($anonymous['status'])->toBe(302)
        ->and((string) $anonymous['location'])->not->toContain('token=')
        ->and((string) $anonymous['location'])->toContain('/login');

    // A member of another workspace: the same 404 as an id that exists
    // nowhere, and no token minted for them either.
    $refused = followArtifactViewUrl($viewUrl, $outsider);

    expect($refused['status'])->toBe(404)
        ->and($refused['location'])->toBeNull();

    // The member who was sent the link: the viewer renders, and the frame it
    // renders carries a token bound to this artifact, which is the thing that
    // makes the link open.
    $followed = followArtifactViewUrl($viewUrl, $member);

    expect($followed['status'])->toBe(200)
        ->and($followed['location'])->toBeNull();

    // Inertia serialises the page props as JSON, so the frame URL's slashes
    // are escaped; the token's own charset (hex, base36 viewer, `p`/`m` scope,
    // dots) is not, so it can be read directly.
    preg_match('#token=([0-9A-Za-z._-]+)#', $followed['body'], $matches);
    $minted = (string) ($matches[1] ?? '');
    $now = now()->timestamp;

    expect($minted)->not->toBe('')
        // A credential for this artifact...
        ->and(artifactTokenVerifies($minted, ARTIFACT_LINK_ID, ARTIFACT_LINK_SECRET, $now))->toBeTrue()
        // ...and not for another artifact id, nor under another secret.
        ->and(artifactTokenVerifies($minted, 'ffffffffffffffffffffffffffffffff', ARTIFACT_LINK_SECRET, $now))->toBeFalse()
        ->and(artifactTokenVerifies($minted, ARTIFACT_LINK_ID, 'some-other-secret', $now))->toBeFalse();
})->with(['deploy_artifact', 'get_artifact']);

test('get_artifact hands a public artifact the one short link without a token', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'rub-367-fetch-public']);
    $token = remoteMcpToken($team);
    config([
        'services.worker.base_url' => 'https://worker.test',
        'app.public_base_url' => 'https://artfct.dev',
    ]);
    Http::fake([
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID => Http::response([
            'id' => ARTIFACT_LINK_ID,
            'tier' => 'public',
            'entrypoint' => 'index.html',
            'created_at' => '2026-09-20T00:00:00Z',
            'expires_at' => null,
            'title' => 'A public report',
            'description' => 'A safe summary',
        ], 200),
    ]);

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'get_artifact', 'arguments' => ['id' => ARTIFACT_LINK_ID]],
    ])->assertOk();

    expect($response->json('result.structuredContent.view_url'))
        ->toBe(route('artifacts.show', ['artifactId' => ARTIFACT_LINK_ID]));
});

test('artifact links fail closed when no signing secret is configured', function () {
    config(['services.artifact_access.token_secret' => null]);

    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>No secret</title><p>Summary</p>';
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID, 'tier' => 'secure', 'missing_files' => []], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID => Http::response(['id' => ARTIFACT_LINK_ID, 'tier' => 'permanent', 'entrypoint' => 'index.html'], 200),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $deploy = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html]],
    ]);

    $deploy->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.type', 'text')
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'signed_link_unavailable')
        ->assertJsonPath('result.content.0._meta.artfct.retryable', false)
        ->assertJsonMissingPath('result.content.0._meta.artfct.nextAction')
        ->assertJsonMissingPath('result.structuredContent.view_url');

    $retrieval = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
        'params' => ['name' => 'get_artifact', 'arguments' => ['id' => ARTIFACT_LINK_ID]],
    ]);

    $retrieval->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'signed_link_unavailable')
        ->assertJsonPath('result.content.0._meta.artfct.retryable', false)
        ->assertJsonMissingPath('result.structuredContent.view_url');

    // No raw URL is offered as a substitute for the missing signed link.
    expect($deploy->getContent())->not->toContain('worker.test')
        ->and($retrieval->getContent())->not->toContain('worker.test')
        ->and($deploy->json('result.content.0.text'))->toContain('not configured')
        ->and(McpActivity::query()->where('team_id', $team->id)->where('outcome', 'signed_link_unavailable')->count())->toBe(2);
});

test('a public artifact still gets the short link with no signing secret configured', function () {
    config(['services.artifact_access.token_secret' => null]);

    $team = Team::factory()->create(['plan' => Plan::Team, 'slug' => 'rub-367-public-no-secret']);
    $token = remoteMcpToken($team);
    $html = '<!doctype html><title>Public no secret</title><p>Summary</p>';
    $sha = hash('sha256', $html);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts' => Http::response(['id' => ARTIFACT_LINK_ID, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID, 'tier' => 'public', 'missing_files' => [$sha]], 201),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/files/*' => Http::response('', 204),
    ]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => $html, 'tier' => 'public']],
    ])->assertOk();

    // A public artifact renders for anyone, so it needs no signing secret to
    // be linked: it gets the app's short route, not the fail-closed error.
    expect($response->json('result.isError'))->toBeFalse()
        ->and($response->json('result.structuredContent.view_url'))
        ->toBe(route('artifacts.show', ['artifactId' => ARTIFACT_LINK_ID]));
});

test('get_artifact rejects a non-permanent id before contacting the Worker', function () {
    configureArtifactLinks();

    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake();

    // The 10-character ids the removed free tool minted have no D1 row. MCP only
    // addresses permanent artifacts, so the id fails closed at validation
    // rather than round-tripping the Worker.
    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'get_artifact', 'arguments' => ['id' => 'abcdefghij']],
    ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'invalid_request')
        ->assertJsonMissingPath('result.structuredContent.view_url');

    Http::assertNothingSent();
});

test('deploy_artifact refuses over-quota workspaces before contacting the Worker', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    /** @var FakeUsage $usage */
    $usage = app(UsageContract::class);
    $usage->setUsage($team->slug, storageBytes: PHP_INT_MAX, artifactsThisPeriod: 0);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake();

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => '<p>x</p>']],
    ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'quota_exceeded')
        ->assertJsonPath('result.content.0._meta.artfct.nextAction', 'get_usage');

    Http::assertNothingSent();
});

test('deploy_artifact maps Worker refusals to stable errors', function (int $status, array $body, string $code, bool $retryable) {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake(['worker.test/v1/artifacts' => Http::response($body, $status)]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => '<p>x</p>']],
    ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', $code)
        ->assertJsonPath('result.content.0._meta.artfct.retryable', $retryable);
})->with([
    'rate limited' => [429, [], 'rate_limited', true],
    'worker quota' => [403, ['error' => ['code' => 'quota_exceeded']], 'quota_exceeded', false],
    'invalid manifest' => [422, ['error' => ['code' => 'validation_failed']], 'deployment_rejected', false],
    'Worker outage' => [500, ['error' => ['code' => 'internal_error']], 'upstream_unavailable', true],
    'gateway timeout' => [504, [], 'upstream_unavailable', true],
    'explicit lock contention' => [503, ['error' => ['code' => 'internal_error', 'details' => ['retryable' => true]]], 'upstream_unavailable', true],
]);

test('deploy_artifact reports an unavailable artifact service instead of an internal error', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake(['worker.test/*' => Http::response(['error' => 'unauthorized'], 401)]);
    app()->bind(UsageContract::class, RealUsage::class);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => '<h1>x</h1>']],
    ])->assertOk()
        ->assertJsonMissingPath('error')
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'upstream_unavailable')
        ->assertJsonPath('result.content.0._meta.artfct.retryable', true);
});

test('deploy_artifact requires the deploy scope', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team, TeamRole::Viewer);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => '<p>x</p>']],
    ])->assertOk()
        ->assertJsonPath('result.isError', true);

    expect(McpActivity::query()->where('team_id', $team->id)->where('tool', 'deploy_artifact')->where('outcome', 'denied')->exists())->toBeTrue();
});

// The retrieval half of the telemetry chain, and the join the open-correlation
// depends on. ArtifactViewedHandler correlates a later open by matching
// `mcp_activities.actor` against the Worker event's `viewer_user_id`, and
// McpTelemetry writes `actor` from the credential's `user_id` claim. So if the
// claim were anything other than the user id, the correlation would never fire
// in production -- while handler tests that set `actor` through the factory
// would still pass. This asserts the value a real call actually records.
test('a real retrieval records the artifact and the actor the correlation matches on', function () {
    configureArtifactLinks();

    $team = Team::factory()->create();

    configureSigning(testSigningKey());
    $user = memberOfTeam($team, TeamRole::Admin);
    $token = OrgJwtService::default()->mint($team, $user, TeamRole::Admin)['token'];

    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID => Http::response([
            'id' => ARTIFACT_LINK_ID,
            'tier' => 'permanent',
            'entrypoint' => 'index.html',
            'created_at' => '2026-09-20T00:00:00Z',
            'expires_at' => null,
            'title' => 'A report',
            'description' => 'A safe summary',
        ], 200),
    ]);

    $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'get_artifact', 'arguments' => ['id' => ARTIFACT_LINK_ID]],
    ])->assertOk();

    $activity = McpActivity::query()
        ->where('team_id', $team->id)
        ->where('tool', 'get_artifact')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->artifact_id)->toBe(ARTIFACT_LINK_ID, 'the retrieval must record which artifact was retrieved')
        ->and($activity->outcome)->toBe('success')
        ->and($activity->actor)->toBe((string) $user->id, 'actor must be the user id the open-correlation matches against');
});

test('ChatGPT discovers the sign-in tool and gets a tool-level OAuth challenge without a workspace', function () {
    $endpoint = '/mcp/chatgpt';
    $metadata = '/.well-known/oauth-protected-resource/mcp/chatgpt';

    $this->getJson($metadata)
        ->assertOk()
        ->assertJsonPath('resource', url($endpoint))
        ->assertJsonStructure(['authorization_servers', 'scopes_supported']);

    $this->postJson($endpoint, [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'ChatGPT', 'version' => '1'],
        ],
    ])->assertOk()->assertHeaderMissing('MCP-Session-Id');

    $catalog = $this->postJson($endpoint, [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list',
    ])->assertOk();

    $tool = collect($catalog->json('result.tools'))->firstWhere('name', 'get_connection');
    expect($tool['_meta']['securitySchemes'])->toBe([
        ['type' => 'noauth'],
        ['type' => 'oauth2', 'scopes' => ['artifacts:read']],
    ]);

    foreach ($catalog->json('result.tools') as $tool) {
        if ($tool['name'] !== 'get_connection') {
            expect($tool['_meta']['securitySchemes'])->toBe([
                ['type' => 'oauth2', 'scopes' => $tool['_meta']['artfct']['requiredScopes']],
            ]);
        }
    }

    $call = [
        'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call',
        'params' => ['name' => 'get_connection', 'arguments' => (object) []],
    ];
    $challenge = $this->postJson($endpoint, $call)
        ->assertOk()
        ->assertJsonPath('id', 3)
        ->assertJsonPath('result.isError', true)
        ->assertJsonMissingPath('result.structuredContent')
        ->json('result._meta')['mcp/www_authenticate'][0];

    expect($challenge)->toContain(
        'resource_metadata="'.url($metadata).'"',
        'scope="artifacts:read"',
        'error="invalid_token"',
        'error_description="Sign in to Artfct to continue"',
    );

    $this->postJson($endpoint, array_replace($call, ['params' => ['name' => 'search_artifacts']]))
        ->assertUnauthorized()
        ->assertHeaderContains('WWW-Authenticate', 'resource_metadata="'.url($metadata).'"');
    expect(McpConnection::query()->count())->toBe(0);

    $this->withToken('invalid')->postJson($endpoint, $call)->assertUnauthorized();

    $team = Team::factory()->create(['name' => 'Selected workspace']);
    $this->withToken(remoteMcpToken($team))->postJson($endpoint, $call)
        ->assertUnauthorized();
    $user = memberOfTeam($team, TeamRole::Admin);
    $mint = fn (array $scopes): string => OrgJwtService::default()
        ->mint($team, $user, TeamRole::Admin, scopes: $scopes, resource: url($endpoint))['token'];

    $this->withToken($mint(['usage:read']))->postJson($endpoint, $call)
        ->assertOk()->assertJsonPath('result.isError', true)
        ->assertJsonMissingPath('result.structuredContent')
        ->assertJsonFragment(['mcp/www_authenticate' => [
            'Bearer resource_metadata="'.url($metadata).'", scope="usage:read artifacts:read", error="insufficient_scope", error_description="Grant the required permission to continue"',
        ]]);

    $this->withToken($mint(['artifacts:read']))->postJson($endpoint, [
        ...$call,
        'params' => ['name' => 'deploy_artifact'],
    ])->assertOk()->assertJsonPath('result.isError', true)
        ->assertJsonFragment(['mcp/www_authenticate' => [
            'Bearer resource_metadata="'.url($metadata).'", scope="artifacts:read artifacts:deploy", error="insufficient_scope", error_description="Grant the required permission to continue"',
        ]]);

    $this->postJson($endpoint, $call)
        ->assertOk()
        ->assertJsonPath('result.structuredContent.organization_name', 'Selected workspace')
        ->assertJsonStructure(['result' => ['structuredContent' => ['search' => ['enabled']]]]);

    $this->withHeader('MCP-Session-Id', 'unregistered-session')->postJson($endpoint, $call)
        ->assertNotFound()
        ->assertJsonPath('error.data.artfct.errorCode', 'session_expired');
});

test('hosted MCP links artifact and library tools to readable MCP Apps', function () {
    $team = Team::factory()->create(['name' => 'Library workspace']);
    $this->withToken(remoteMcpToken($team));

    $rpc = fn (string $method, array $params = []) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
    ]);
    $catalog = collect($rpc('tools/list')->assertOk()->json('result.tools'))->keyBy('name');
    foreach (['deploy_artifact', 'get_artifact'] as $tool) {
        expect($catalog[$tool]['_meta']['ui']['resourceUri'])->toBe('ui://artfct/artifact-card');
    }
    expect($catalog['browse_library']['_meta']['ui']['resourceUri'])->toBe('ui://artfct/library')
        ->and($catalog['browse_library']['_meta']['openai/ui']['entrypoints'][0]['type'])->toBe('global')
        ->and($catalog['browse_library']['_meta']['com.google.antigravity/ui']['entrypoints'][0]['type'])->toBe('global');

    $rpc('tools/call', ['name' => 'browse_library'])
        ->assertOk()->assertJsonPath('result.structuredContent.organization_name', 'Library workspace');

    foreach (['artifact-card' => 'Open in Artfct', 'library' => 'search_artifacts'] as $view => $expected) {
        $html = $rpc('resources/read', ['uri' => 'ui://artfct/'.$view])
            ->assertOk()->assertJsonPath('result.contents.0.mimeType', 'text/html;profile=mcp-app')
            ->assertJsonPath('result.contents.0._meta.ui.domain', rtrim((string) config('app.url'), '/'))
            ->assertJsonPath('result.contents.0._meta.ui.csp.resourceDomains', [rtrim((string) config('app.url'), '/')])
            ->json('result.contents.0.text');
        expect($html)->toContain($expected, '#701a24')
            ->not->toContain('fonts.bunny.net');

        if ($view === 'library') {
            expect($html)->toContain(
                'Start from a template',
                'Team collaboration',
                'Docs and decisions',
                'Visuals and specs',
                'Start from blank',
                'id="recent-section"',
                'list_templates',
                'pull_template',
                'list_collections',
            );
            expect(strpos($html, 'id="templates-heading"'))
                ->toBeLessThan(strpos($html, 'id="recent-section"'));
        }
    }
});

test('native plugin settings use and clear the same personal preference as chat', function (string $endpoint) {
    configureSigning(testSigningKey());
    $team = Team::factory()->create();
    $actor = memberOfTeam($team, TeamRole::Admin);
    $token = OrgJwtService::default()->mint(
        $team, $actor, TeamRole::Admin, scopes: ['artifacts:read'],
        resource: $endpoint === '/mcp/chatgpt' ? url($endpoint) : null,
    )['token'];
    $call = fn (string $tool, array $arguments = []) => $this->withToken($token)->postJson($endpoint, [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => (object) $arguments],
    ])->assertOk();

    $call('read_plugin_settings')->assertJsonPath('result.structuredContent.values.save_to_artfct', 'workspace default')
        ->assertJsonPath('result.structuredContent.schema.properties.save_to_artfct.enum', ['workspace default', 'ask', 'never']);
    $listed = $this->withToken($token)->postJson($endpoint, [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['per_page' => 50],
    ])->assertOk()->json('result.tools');
    $input = collect($listed)->firstWhere('name', 'update_plugin_settings')['inputSchema']['properties']['set']['properties']['save_to_artfct'];
    expect($input['enum'])->toContain('always')
        ->and($input['description'])->toContain('works as `ask`');
    $call('update_plugin_settings', ['set' => ['save_to_artfct' => 'always']])
        ->assertJsonPath('result.structuredContent.values.save_to_artfct', 'ask')
        ->assertJsonPath('result.structuredContent.notice', 'The saved choice `always` is no longer available and now works as `ask`.');
    UserPreference::query()->where('user_id', $actor->id)->update(['value' => 'always']);
    $call('read_plugin_settings')->assertJsonPath('result.structuredContent.values.save_to_artfct', 'ask');
    $call('update_plugin_settings', ['set' => ['save_to_artfct' => 'never']])
        ->assertJsonPath('result.structuredContent.values.save_to_artfct', 'never')
        ->assertJsonMissingPath('result.structuredContent.notice');
    $call('get_connection')->assertJsonPath('result.structuredContent.preferences.save_to_artfct.value', 'never');
    $call('update_plugin_settings', ['set' => ['save_to_artfct' => 'workspace default']])
        ->assertJsonPath('result.structuredContent.values.save_to_artfct', 'workspace default');
    $call('get_connection')->assertJsonPath('result.structuredContent.preferences.save_to_artfct.source', 'default');
    $call('update_plugin_settings', ['set' => ['save_to_artfct' => 'always', 'scope' => 'team']])
        ->assertJsonPath('result.isError', true);
    $call('get_connection')->assertJsonPath('result.structuredContent.preferences.save_to_artfct.source', 'default');
})->with(['/mcp', '/mcp/chatgpt']);
