<?php

use App\Enums\PaymentStatus;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\McpActivity;
use App\Models\McpConnection;
use App\Models\OAuthRefreshToken;
use App\Models\OrgToken;
use App\Models\Team;
use App\Models\User;
use App\Services\Auth\OrgJwtService;
use App\Services\Identity\ScimProvisioningService;
use App\Support\AiToolSetup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Runs the PKCE flow end to end and returns the token response payload.
 *
 * @return array{access_token: string, refresh_token: string}
 */
function mcpOAuthTokens(Team $team, User $user): array
{
    $verifier = str_repeat('m', 64);
    configureSigning(testSigningKey());
    $parameters = oauthParameters(oauthChallenge($verifier));

    $authorization = test()->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $token = test()->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    return ['access_token' => $token->json('access_token'), 'refresh_token' => $token->json('refresh_token')];
}

function mcpAdminOf(Team $team): User
{
    return memberOfTeam($team, TeamRole::Admin);
}

function mcpInitialize(string $token)
{
    return test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [],
    ]);
}

test('a refresh token rotates and replaying the old one revokes the connection', function () {
    $team = Team::factory()->create();
    $user = mcpAdminOf($team);
    $tokens = mcpOAuthTokens($team, $user);
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $tokens['refresh_token'],
        'client_id' => 'test-native-client',
    ])->assertOk();

    expect($refreshed->json('refresh_token'))->not->toBe($tokens['refresh_token']);
    mcpInitialize($refreshed->json('access_token'))->assertOk();

    $this->travel(31)->seconds();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $tokens['refresh_token'],
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0);
    mcpInitialize($refreshed->json('access_token'))->assertUnauthorized();
});

test('refresh token replay persists and retries a failed worker denylist write', function () {
    $team = Team::factory()->create();
    $tokens = mcpOAuthTokens($team, mcpAdminOf($team));
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake([
        'worker.test/v1/internal/revocations' => Http::sequence()
            ->push([], 503)
            ->push([], 503)
            ->push([], 503)
            ->push([], 503)
            ->push([], 200)
            ->push([], 200),
    ]);

    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $tokens['refresh_token'],
        'client_id' => 'test-native-client',
    ])->assertOk();

    mcpInitialize($refreshed->json('access_token'))->assertOk();

    $this->travel(31)->seconds();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $tokens['refresh_token'],
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    $retry = DB::table('org_token_revocation_retries')->first();
    expect($retry)->not->toBeNull()
        ->and($retry->completed_at)->toBeNull()
        ->and($retry->attempts)->toBe(0)
        ->and(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->exists())->toBeFalse()
        ->and(OrgToken::query()->where('team_id', $team->id)->whereNull('revoked_at')->exists())->toBeFalse();

    $this->artisan('app:retry-org-token-revocations')->assertSuccessful();

    expect(DB::table('org_token_revocation_retries')->whereNull('completed_at')->count())->toBe(2);

    $this->travel(61)->seconds();
    $this->artisan('app:retry-org-token-revocations')->assertSuccessful();

    expect(DB::table('org_token_revocation_retries')->whereNotNull('completed_at')->count())->toBe(2);
    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer test-revocation-secret'));
});

test('a legacy refresh-token replay with no connection link queues every matching access token for retry', function () {
    $team = Team::factory()->create();
    $tokens = mcpOAuthTokens($team, mcpAdminOf($team));
    $legacyRefreshToken = OAuthRefreshToken::query()
        ->where('token_hash', hash('sha256', $tokens['refresh_token']))
        ->firstOrFail();
    $legacyRefreshToken->forceFill(['mcp_connection_id' => null])->save();
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake([
        'worker.test/v1/internal/revocations' => Http::sequence()
            ->push([], 503)
            ->push([], 503)
            ->push([], 200)
            ->push([], 200),
    ]);

    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $tokens['refresh_token'],
        'client_id' => 'test-native-client',
    ])->assertOk();

    mcpInitialize($refreshed->json('access_token'))->assertOk();

    $this->travel(31)->seconds();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $tokens['refresh_token'],
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(DB::table('org_token_revocation_retries')->count())->toBe(2)
        ->and(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->exists())->toBeFalse()
        ->and(OrgToken::query()->where('team_id', $team->id)->whereNull('revoked_at')->exists())->toBeFalse();
});

test('a refresh token issued to one client cannot be redeemed by another', function () {
    $team = Team::factory()->create();
    $tokens = mcpOAuthTokens($team, mcpAdminOf($team));

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $tokens['refresh_token'],
        'client_id' => 'someone-else',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
});

test('revoking the refresh token stops the access token and the refresh path', function () {
    $team = Team::factory()->create();
    $tokens = mcpOAuthTokens($team, mcpAdminOf($team));
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();
    mcpInitialize($tokens['access_token'])->assertOk();

    $this->postJson('/oauth/revoke', ['token' => $tokens['refresh_token']])->assertOk();

    mcpInitialize($tokens['access_token'])->assertUnauthorized();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $tokens['refresh_token'],
        'client_id' => 'test-native-client',
    ])->assertStatus(400);
});

test('revoking an unknown token answers the same as a known one', function () {
    $this->postJson('/oauth/revoke', ['token' => 'not-a-real-token'])->assertOk();
});

test('oauth revocation does not report success or mutate local state when the worker denylist fails', function () {
    $team = Team::factory()->create();
    $tokens = mcpOAuthTokens($team, mcpAdminOf($team));
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake(['worker.test/v1/internal/revocations' => Http::response([], 503)]);

    $this->postJson('/oauth/revoke', ['token' => $tokens['refresh_token']])->assertStatus(503)
        ->assertJsonPath('error', 'server_error');

    expect(OAuthRefreshToken::query()->where('team_id', $team->id)->whereNotNull('revoked_at')->exists())->toBeFalse()
        ->and(McpConnection::query()->where('team_id', $team->id)->whereNotNull('revoked_at')->exists())->toBeFalse()
        ->and(OrgToken::query()->where('team_id', $team->id)->whereNotNull('revoked_at')->exists())->toBeFalse();
});

test('oauth access-token revocation fails closed when the worker denylist fails', function () {
    $team = Team::factory()->create();
    $tokens = mcpOAuthTokens($team, mcpAdminOf($team));
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake(['worker.test/v1/internal/revocations' => Http::response([], 503)]);

    $this->postJson('/oauth/revoke', ['token' => $tokens['access_token']])->assertStatus(503)
        ->assertJsonPath('error', 'server_error');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNotNull('revoked_at')->exists())->toBeFalse()
        ->and(OrgToken::query()->where('team_id', $team->id)->whereNotNull('revoked_at')->exists())->toBeFalse();
});

test('an expired access token is rejected', function () {
    $team = Team::factory()->create();
    configureSigning(testSigningKey());
    $user = mcpAdminOf($team);
    $expired = OrgJwtService::default()->mint($team, $user, TeamRole::Admin, -60)['token'];

    mcpInitialize($expired)->assertUnauthorized();
});

test('a token minted for another issuer or audience is rejected', function (string $setting) {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    mcpInitialize($token)->assertOk();

    config([$setting => 'https://elsewhere.example']);

    mcpInitialize($token)->assertUnauthorized();
})->with([
    'wrong issuer' => 'services.org_jwt.issuer',
    'wrong audience' => 'services.org_jwt.audience',
]);

test('malformed and foreign bearer tokens are rejected', function (string $token) {
    configureSigning(testSigningKey());

    mcpInitialize($token)->assertUnauthorized();
})->with([
    'garbage' => 'not-a-jwt',
    'unsigned' => 'eyJhbGciOiJub25lIiwidHlwIjoiSldUIn0.eyJvcmciOiJ4In0.',
    'wrong signature' => 'eyJhbGciOiJSUzI1NiJ9.eyJvcmciOiJ4In0.AAAA',
    'empty segments' => '..',
]);

test('malformed JSON-RPC bodies never cause a server error', function (mixed $body) {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    // postJson applies withToken; raw call() with only CONTENT_TYPE/ACCEPT was
    // dropping Authorization and only asserting unauthenticated 401s (< 500).
    if (is_string($body)) {
        $response = $this->withToken($token)->call('POST', '/mcp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ], $body);
    } else {
        $response = $this->withToken($token)->postJson('/mcp', $body);
    }

    expect($response->getStatusCode())->toBeLessThan(500);
    $payload = json_decode($response->getContent(), true);

    if (is_array($payload) && ! array_is_list($payload) && array_key_exists('jsonrpc', $payload)) {
        expect($payload['jsonrpc'])->toBe('2.0');
        expect(array_key_exists('result', $payload) || array_key_exists('error', $payload))->toBeTrue();
    }
})->with([
    'not json' => '{{{',
    'empty' => '',
    'scalar' => '42',
    'null' => 'null',
    'list of scalars' => '[1,2,3]',
    'missing method' => [['jsonrpc' => '2.0', 'id' => 1]],
    'numeric method' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 7]],
    'wrong version' => [['jsonrpc' => '1.0', 'id' => 1, 'method' => 'initialize']],
    'params as string' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => 'x']],
    'boolean id' => [['jsonrpc' => '2.0', 'id' => true, 'method' => 'initialize', 'params' => []]],
    'tool name as array' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => ['x']]]],
    'unknown tool' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'nope']]],
    'arguments as string' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_usage', 'arguments' => 'x']]],
    'huge id' => [['jsonrpc' => '2.0', 'id' => str_repeat('a', 5000), 'method' => 'ping']],
    'deep nesting' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_artifact', 'arguments' => ['id' => [[[[['x']]]]]]]]],
]);

test('tool arguments of the wrong type return a tool error, not a crash', function (string $tool, array $arguments) {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake();

    $response = $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments],
    ]);

    expect($response->getStatusCode())->toBeLessThan(500);
    Http::assertNothingSent();
})->with([
    'artifact id as array' => ['get_artifact', ['id' => ['x']]],
    'artifact id path traversal' => ['get_artifact', ['id' => '../../admin']],
    'read artifact id as array' => ['read_artifact', ['id' => ['x']]],
    'read artifact id path traversal' => ['read_artifact', ['id' => '../../admin']],
    'read source path as array' => ['read_artifact', ['id' => 'abc123def4567', 'format' => 'source', 'path' => ['x']]],
    'edit artifact id path traversal' => ['edit_artifact', ['artifact_id' => '../../admin', 'base_version' => 1, 'edits' => [['old_text' => 'a', 'new_text' => 'b']]]],
    'edits as string' => ['edit_artifact', ['artifact_id' => 'abc123def4567', 'base_version' => 1, 'edits' => 'x']],
    'edit entry as string' => ['edit_artifact', ['artifact_id' => 'abc123def4567', 'base_version' => 1, 'edits' => ['x']]],
    'edit text as array' => ['edit_artifact', ['artifact_id' => 'abc123def4567', 'base_version' => 1, 'edits' => [['old_text' => ['a'], 'new_text' => 'b']]]],
    'search query as object' => ['search_artifacts', ['query' => ['a' => 'b']]],
    'collection name as array' => ['create_collection', ['name' => ['x']]],
]);

test('no bearer credential is persisted in activity, connections or refresh tokens', function () {
    $team = Team::factory()->create();
    $tokens = mcpOAuthTokens($team, mcpAdminOf($team));

    mcpInitialize($tokens['access_token'])->assertOk();
    $this->withToken($tokens['access_token'])->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
        'params' => ['name' => 'get_usage', 'arguments' => []],
    ])->assertOk();

    $stored = json_encode([
        McpActivity::query()->get()->toArray(),
        McpConnection::query()->get()->toArray(),
        OAuthRefreshToken::query()->get()->toArray(),
    ], JSON_THROW_ON_ERROR);

    expect($stored)->not->toContain($tokens['access_token'])->not->toContain($tokens['refresh_token']);
    expect(OAuthRefreshToken::query()->value('token_hash'))->not->toBe($tokens['refresh_token']);
});

test('OAuth and MCP entry points never write bearer credentials to application logs', function () {
    $logPath = tempnam(sys_get_temp_dir(), 'mcp-security-log');
    expect($logPath)->not->toBeFalse();

    config([
        'logging.default' => 'mcp-security-test',
        'logging.channels.mcp-security-test' => [
            'driver' => 'single',
            'path' => $logPath,
            'replace_placeholders' => true,
        ],
    ]);
    app()->forgetInstance('log');

    $team = Team::factory()->create();
    $user = mcpAdminOf($team);
    $verifier = str_repeat('m', 64);
    configureSigning(testSigningKey());
    $parameters = oauthParameters(oauthChallenge($verifier));

    // Authorize → code (literal code must never hit logs).
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);
    $authorizationCode = $query['code'] ?? '';
    expect($authorizationCode)->not->toBe('');

    $token = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $authorizationCode,
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();
    $accessToken = $token->json('access_token');
    $refreshToken = $token->json('refresh_token');
    expect($accessToken)->not->toBeEmpty()->and($refreshToken)->not->toBeEmpty();

    // Canary code on a rejected exchange (oauth.token_rejected logs run here).
    $canaryCode = 'canary-oauth-code-RUB381-do-not-log';
    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $canaryCode,
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();
    mcpInitialize($accessToken)->assertOk();
    $this->withToken($accessToken)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
        'params' => ['name' => 'get_usage', 'arguments' => []],
    ])->assertOk();

    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $refreshToken,
        'client_id' => 'test-native-client',
    ])->assertOk();
    $this->postJson('/oauth/revoke', ['token' => $refreshed->json('refresh_token')])->assertOk();

    $written = (string) file_get_contents($logPath);
    @unlink($logPath);

    expect($written)->not->toContain($authorizationCode)
        ->not->toContain($canaryCode)
        ->not->toContain($accessToken)
        ->not->toContain($refreshToken)
        ->not->toContain($refreshed->json('access_token'))
        ->not->toContain($refreshed->json('refresh_token'));
});

test('MCP error payloads and activity telemetry never echo bearer credentials', function () {
    configureArtifactLinks();

    $team = Team::factory()->create();
    $tokens = mcpOAuthTokens($team, mcpAdminOf($team));
    $accessToken = $tokens['access_token'];

    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/*' => Http::response([
            'error' => 'simulated',
            // If a handler ever echoed the inbound Authorization header into an
            // upstream body and then surfaced it, this canary would appear in
            // the client-visible error payload.
            'authorization' => 'Bearer '.$accessToken,
            'message' => 'secret leak '.$accessToken,
        ], 500),
    ]);

    $errorResponse = $this->withToken($accessToken)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call',
        'params' => ['name' => 'get_artifact', 'arguments' => ['id' => ARTIFACT_LINK_ID]],
    ])->assertOk();

    $payload = (string) $errorResponse->getContent();
    expect($payload)->not->toContain($accessToken)
        ->not->toContain($tokens['refresh_token'])
        ->and($errorResponse->json('result.isError'))->toBeTrue();

    $activity = json_encode(McpActivity::query()->get()->toArray(), JSON_THROW_ON_ERROR);
    expect($activity)->not->toContain($accessToken)->not->toContain($tokens['refresh_token']);
});

test('hosted setup surfaces never render a raw OAuth or access token', function () {
    $team = Team::factory()->create();
    $user = mcpAdminOf($team);
    $tokens = mcpOAuthTokens($team, $user);
    McpConnection::factory()->create([
        'team_id' => $team->id,
        'user_id' => $user->id,
        'name' => 'Cursor on laptop',
    ]);

    $connections = $this->actingAs($user)->get(route('teams.mcp-connections.index', $team))->assertOk();
    $connectionsBody = (string) $connections->getContent();
    expect($connectionsBody)->not->toContain($tokens['access_token'])
        ->not->toContain($tokens['refresh_token']);

    $prompt = AiToolSetup::forCurrentEnvironment()->agentSetupPrompt();
    expect($prompt)->toContain('Never ask me for a password or a token')
        ->and($prompt)->not->toContain($tokens['access_token'])
        ->and($prompt)->not->toContain($tokens['refresh_token'])
        ->and($prompt)->not->toMatch('/Bearer\s+\S+/');

    $home = $this->get(route('home'))->assertOk();
    expect((string) $home->getContent())->not->toContain($tokens['access_token'])
        ->not->toContain($tokens['refresh_token']);
});

test('a past-due workspace keeps reading artifacts but cannot deploy', function () {
    configureArtifactLinks();

    $team = Team::factory()->create(['plan' => Plan::Team, 'payment_status' => PaymentStatus::PastDue]);
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake(['worker.test/v1/artifacts/'.ARTIFACT_LINK_ID => Http::response([
        'id' => ARTIFACT_LINK_ID, 'tier' => 'permanent', 'entrypoint' => 'index.html',
        'created_at' => '2026-09-20T00:00:00Z', 'expires_at' => null, 'title' => 'Still readable',
    ], 200)]);

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'get_artifact', 'arguments' => ['id' => ARTIFACT_LINK_ID]],
    ])->assertOk()->assertJsonPath('result.structuredContent.title', 'Still readable');

    $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => ['html' => '<h1>x</h1>']],
    ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'quota_exceeded');
});

test('two organizations never see each others MCP activity or connections', function () {
    $teamA = Team::factory()->create();
    $teamB = Team::factory()->create();
    $tokenA = remoteMcpToken($teamA);
    $tokenB = OrgJwtService::default()->mint($teamB, mcpAdminOf($teamB), TeamRole::Admin)['token'];

    foreach ([$tokenA, $tokenB] as $token) {
        $this->withToken($token)->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'get_usage', 'arguments' => []],
        ])->assertOk();
    }

    $activityA = McpActivity::query()->where('team_id', $teamA->id)->get();
    $activityB = McpActivity::query()->where('team_id', $teamB->id)->get();
    expect($activityA)->not->toBeEmpty()->and($activityB)->not->toBeEmpty();
    expect($activityA->pluck('id')->intersect($activityB->pluck('id')))->toBeEmpty();
    expect(McpConnection::query()->where('team_id', $teamA->id)->pluck('id')
        ->intersect(McpConnection::query()->where('team_id', $teamB->id)->pluck('id')))->toBeEmpty();

    $memberA = User::factory()->create();
    $this->actingAs($memberA)->get(route('teams.mcp-connections.index', $teamB))->assertNotFound();
});

test('a removed user cannot trade an open session or a refresh token for new access', function (bool $removed) {
    $this->withoutVite();
    config(['services.org_jwt.revocation_write_secret' => 'rev-secret']);
    $team = Team::factory()->create();
    $user = memberOfTeam($team, TeamRole::Member);
    $user->externalIdentities()->create([
        'provider' => "scim:{$team->id}",
        'external_id' => 'ext-user-3',
        'email' => $user->email,
    ]);
    $tokens = mcpOAuthTokens($team, $user);
    Http::fake(['*' => Http::response(['revoked' => true])]);

    if ($removed) {
        expect(app(ScimProvisioningService::class)->deprovision($team, 'ext-user-3'))->toBeTrue();
    }

    $refresh = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $tokens['refresh_token'],
        'client_id' => 'test-native-client',
    ]);
    $open = $this->actingAs($user->fresh())->get(route('artifacts.open', ['artifactId' => ARTIFACT_LINK_ID]));

    if ($removed) {
        $refresh->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $open->assertRedirect(route('login'));
        $this->assertGuest();
    } else {
        $refresh->assertOk();
        $this->assertAuthenticated();
    }
})->with(['removed' => true, 'still a member' => false]);
