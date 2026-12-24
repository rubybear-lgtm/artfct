<?php

use App\Enums\AuthMode;
use App\Enums\TeamRole;
use App\Models\McpConnection;
use App\Models\OAuthClient;
use App\Models\OAuthRefreshToken;
use App\Models\OrgToken;
use App\Models\Team;
use App\Models\User;
use App\Services\Auth\OrgJwtService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\Fluent\AssertableJson;
use Illuminate\Validation\ValidationException;

test('publishes MCP authorization metadata', function () {
    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJson(fn (AssertableJson $json) => $json
            ->where('response_types_supported.0', 'code')
            ->where('grant_types_supported.0', 'authorization_code')
            ->where('code_challenge_methods_supported.0', 'S256')
            ->where('token_endpoint_auth_methods_supported.0', 'none')
            ->where('scopes_supported', [
                'artifacts:read',
                'artifacts:deploy',
                'artifacts:delete',
                'comments:write',
                'collections:read',
                'collections:write',
                'usage:read',
                'data:read',
                'data:write',
                'openid',
                'email',
            ])
            ->where('userinfo_endpoint', route('oauth.userinfo'))
            ->where('registration_endpoint', route('oauth.register'))
            ->where('revocation_endpoint', route('oauth.revoke'))
            ->where('client_id_metadata_document_supported', false)
            ->etc());

    $this->getJson('/.well-known/oauth-protected-resource')
        ->assertOk()
        ->assertJsonPath('authorization_servers.0', config('services.org_jwt.issuer'))
        ->assertJsonPath('scopes_supported', [
            'artifacts:read',
            'artifacts:deploy',
            'artifacts:delete',
            'comments:write',
            'collections:read',
            'collections:write',
            'usage:read',
            'data:read',
            'data:write',
            'openid',
            'email',
        ]);
});

test('consent carries the risk level the server defines for each requested scope', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);

    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'scope' => 'artifacts:read artifacts:deploy artifacts:delete',
        'team' => $team->slug,
    ])))->assertOk()
        ->assertInertia(fn (AssertableJson $page) => $page
            ->component('oauth/authorize')
            ->where('requestedScopes.0.value', 'artifacts:read')
            ->where('requestedScopes.0.label', 'Read and search your team\'s shared work')
            ->where('requestedScopes.0.risk', 'read')
            ->where('requestedScopes.1.value', 'artifacts:deploy')
            ->where('requestedScopes.1.risk', 'write')
            ->where('requestedScopes.2.value', 'artifacts:delete')
            ->where('requestedScopes.2.label', 'Delete shared work')
            ->where('requestedScopes.2.risk', 'destructive'));
});

test('consent shows the requested workspace selector and preserves the chosen workspace', function () {
    $user = User::factory()->create();
    $firstTeam = Team::factory()->create(['name' => 'First workspace']);
    $secondTeam = Team::factory()->create(['name' => 'Second workspace']);
    $firstTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $secondTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);

    $parameters = oauthParameters('challenge', ['team' => $secondTeam->slug]);

    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query($parameters))
        ->assertOk()
        ->assertInertia(fn (AssertableJson $page) => $page
            ->component('oauth/authorize')
            ->where('clientName', 'Test native client')
            ->where('team.slug', $secondTeam->slug)
            ->where('teams', fn ($teams): bool => $teams->count() === 2
                && $teams->contains('slug', $firstTeam->slug)
                && $teams->contains('slug', $secondTeam->slug)));
});

test('RUB-598: consent without a workspace hint requires an explicit choice for members of several workspaces', function () {
    $user = User::factory()->create();
    $defaultTeam = Team::factory()->create(['name' => 'Default workspace']);
    $pickedTeam = Team::factory()->create(['name' => 'Picked workspace']);
    $defaultTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $pickedTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($defaultTeam);

    // Production MCP clients send no team hint, so the grant must not
    // silently preselect the stale default workspace.
    $parameters = oauthParameters(oauthChallenge('challenge'));

    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query($parameters))
        ->assertOk()
        ->assertInertia(fn (AssertableJson $page) => $page
            ->component('oauth/authorize')
            ->where('team', null)
            ->where('requiresTeamChoice', true)
            ->where('teams', fn ($teams): bool => $teams->count() === 2
                && $teams->contains('slug', $defaultTeam->slug)
                && $teams->contains('slug', $pickedTeam->slug)));
});

test('RUB-598: approving without a workspace issues no code for members of several workspaces', function () {
    $user = User::factory()->create();
    $defaultTeam = Team::factory()->create(['name' => 'Default workspace']);
    $pickedTeam = Team::factory()->create(['name' => 'Picked workspace']);
    $defaultTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $pickedTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($defaultTeam);

    $parameters = oauthParameters(oauthChallenge('challenge'));

    $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
    ])->assertForbidden();

    expect(OrgToken::query()->count())->toBe(0);
});

test('RUB-598: approving for a non-default workspace binds the token to the picked workspace', function () {
    $verifier = str_repeat('v', 64);
    $user = User::factory()->create();
    $defaultTeam = Team::factory()->create(['name' => 'Default workspace']);
    $pickedTeam = Team::factory()->create(['name' => 'Picked workspace']);
    $defaultTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $pickedTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($defaultTeam);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier));

    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $pickedTeam->slug,
    ]);
    $authorization->assertRedirect();
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $token = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ]);

    $token->assertOk()->assertJsonPath('organization', $pickedTeam->slug);

    $claims = (array) json_decode(base64_decode(explode('.', $token->json('access_token'))[1]), true);
    expect($claims['org_id'])->toBe($pickedTeam->slug);
});

test('RUB-598: approving with an empty workspace issues no code', function () {
    $user = User::factory()->create();
    $defaultTeam = Team::factory()->create(['name' => 'Default workspace']);
    $pickedTeam = Team::factory()->create(['name' => 'Picked workspace']);
    $defaultTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $pickedTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($defaultTeam);

    $parameters = oauthParameters(oauthChallenge('challenge'));

    $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => '',
    ])->assertForbidden();

    expect(OrgToken::query()->count())->toBe(0);
});

test('RUB-598: approving for a workspace the account cannot use issues no code', function () {
    $user = User::factory()->create();
    $ownTeam = Team::factory()->create();
    $ownTeam->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);

    $stranger = User::factory()->create();
    $foreignTeam = Team::factory()->create();
    $foreignTeam->memberships()->create(['user_id' => $stranger->id, 'role' => TeamRole::Admin]);

    $parameters = oauthParameters(oauthChallenge('challenge'));

    $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $foreignTeam->slug,
    ])->assertForbidden();

    expect(OrgToken::query()->count())->toBe(0);
});

test('RUB-598: a single-workspace approval without a workspace issues no code', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);

    $parameters = oauthParameters(oauthChallenge('challenge'));

    $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
    ])->assertForbidden();

    expect(OrgToken::query()->count())->toBe(0);
});

test('consent falls back to the client id when the client has no name', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);

    $parameters = oauthParameters('challenge', ['team' => $team->slug]);
    OAuthClient::query()->where('client_id', 'test-native-client')->update(['client_name' => '']);

    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query($parameters))
        ->assertOk()
        ->assertInertia(fn (AssertableJson $page) => $page
            ->component('oauth/authorize')
            ->where('clientName', 'test-native-client'));
});

test('OAuth metadata follows the configured JWT issuer contract', function () {
    config(['services.org_jwt.issuer' => 'https://issuer.example.test/']);

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('issuer', 'https://issuer.example.test');

    $this->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('authorization_servers.0', 'https://issuer.example.test');
});

test('a dedicated OAuth issuer overrides the org-token issuer in discovery documents', function () {
    config([
        'services.org_jwt.issuer' => 'https://artfct.dev',
        'services.oauth.issuer' => 'https://staging.example.test/',
    ]);

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('issuer', 'https://staging.example.test');
    $this->getJson('/.well-known/oauth-protected-resource')
        ->assertOk()
        ->assertJsonPath('authorization_servers.0', 'https://staging.example.test');
});

test('registers a public client and pins its redirect URIs', function () {
    $response = $this->postJson('/oauth/register', [
        'client_name' => 'Acme Agent',
        'redirect_uris' => ['https://agent.acme.test/oauth/callback'],
    ]);

    $response->assertCreated()
        ->assertJsonPath('client_name', 'Acme Agent')
        ->assertJsonPath('token_endpoint_auth_method', 'none')
        ->assertJsonPath('grant_types', ['authorization_code', 'refresh_token']);

    expect(OAuthClient::query()->where('client_id', $response->json('client_id'))->exists())->toBeTrue();
});

test('registering the same client again returns the existing client and spends no creation budget', function () {
    config(['auth.oauth_registration_per_hour' => 1]);
    RateLimiter::clear('oauth-registration:127.0.0.1');

    $payload = [
        'client_name' => 'Google Antigravity',
        'redirect_uris' => ['https://antigravity.google/oauth-callback'],
    ];

    $first = $this->postJson('/oauth/register', $payload)->assertCreated();

    foreach (range(1, 5) as $repeat) {
        $this->postJson('/oauth/register', $payload)
            ->assertCreated()
            ->assertJsonPath('client_id', $first->json('client_id'));
    }

    expect(OAuthClient::query()->where('client_name', 'Google Antigravity')->count())->toBe(1);
});

test('the same client name with different redirect URIs is a different client', function () {
    RateLimiter::clear('oauth-registration:127.0.0.1');

    $a = $this->postJson('/oauth/register', [
        'client_name' => 'Shared Name',
        'redirect_uris' => ['https://one.example.test/callback'],
    ])->assertCreated();
    $b = $this->postJson('/oauth/register', [
        'client_name' => 'Shared Name',
        'redirect_uris' => ['https://two.example.test/callback'],
    ])->assertCreated();

    expect($a->json('client_id'))->not->toBe($b->json('client_id'));
});

test('one client name no longer shares a creation limit across different callers', function () {
    config(['auth.oauth_registration_per_hour' => 2]);
    RateLimiter::clear('oauth-registration:127.0.0.1');
    RateLimiter::clear('oauth-registration:198.51.100.7');

    foreach (['https://a.example.test/cb', 'https://b.example.test/cb'] as $uri) {
        $this->postJson('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => [$uri]])->assertCreated();
    }

    // The first caller has spent its budget, but a different caller registering
    // under the very same name is not locked out.
    $this->postJson('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => ['https://c.example.test/cb']])
        ->assertTooManyRequests();

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->postJson('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => ['https://d.example.test/cb']])
        ->assertCreated();
});

test('a limited registration answers with JSON and Retry-After even without an Accept header', function () {
    config(['auth.oauth_registration_per_hour' => 1]);
    RateLimiter::clear('oauth-registration:127.0.0.1');

    $this->postJson('/oauth/register', ['client_name' => 'One', 'redirect_uris' => ['https://one.example.test/cb']])
        ->assertCreated();

    $limited = $this->call('POST', '/oauth/register', [], [], [], [
        'HTTP_ACCEPT' => 'text/html',
        'CONTENT_TYPE' => 'application/json',
    ], json_encode(['client_name' => 'Two', 'redirect_uris' => ['https://two.example.test/cb']]));

    expect($limited->getStatusCode())->toBe(429)
        ->and($limited->headers->get('Content-Type'))->toContain('application/json')
        ->and($limited->headers->get('Retry-After'))->not->toBeNull()
        ->and($limited->json('error'))->toBe('temporarily_unavailable')
        ->and($limited->json('error_description'))->toBeString();
});

test('the registration burst guard also answers with JSON', function () {
    config(['auth.oauth_registration_per_minute' => 1]);
    RateLimiter::clear('oauth-registration-burst:127.0.0.1');

    $this->postJson('/oauth/register', ['client_name' => 'Burst', 'redirect_uris' => ['https://burst.example.test/cb']])->assertCreated();

    $limited = $this->call('POST', '/oauth/register', [], [], [], ['HTTP_ACCEPT' => 'text/html'], '{}');

    expect($limited->getStatusCode())->toBe(429)
        ->and($limited->headers->get('Content-Type'))->toContain('application/json')
        ->and($limited->headers->get('Retry-After'))->not->toBeNull();
});

test('bounds dynamic registration metadata and rate limits new registrations', function () {
    config(['auth.oauth_registration_per_hour' => 1]);
    RateLimiter::clear('oauth-registration:127.0.0.1');

    $invalidName = $this->postJson('/oauth/register', [
        'client_name' => str_repeat('a', 129),
        'redirect_uris' => ['https://agent.example.test/callback'],
    ]);
    expect($invalidName->status())->toBe(400)
        ->and($invalidName->json('error'))->toBe('invalid_client_metadata');

    $duplicateRedirect = $this->postJson('/oauth/register', [
        'client_name' => 'Acme Agent',
        'redirect_uris' => [
            'https://agent.example.test/callback',
            'https://agent.example.test/callback',
        ],
    ]);
    expect($duplicateRedirect->status())->toBe(400)
        ->and($duplicateRedirect->json('error'))->toBe('invalid_client_metadata');

    $this->postJson('/oauth/register', [
        'client_name' => 'Acme Agent',
        'redirect_uris' => ['https://agent.example.test/callback'],
    ])->assertCreated();

    $this->postJson('/oauth/register', [
        'client_name' => 'Another Agent',
        'redirect_uris' => ['https://another.example.test/callback'],
    ])->assertTooManyRequests()->assertHeader('Retry-After');
});

test('a registered public client can complete the PKCE authorization flow', function (string $endpoint) {
    $registration = $this->postJson('/oauth/register', [
        'client_name' => 'Hosted MCP Client',
        'redirect_uris' => ['https://client.example.test/oauth/callback'],
    ])->assertCreated();
    $clientId = $registration->json('client_id');
    $verifier = str_repeat('v', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Selected workspace']);
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    configureSigning(testSigningKey());
    $resource = $endpoint === '/mcp/chatgpt' ? ['resource' => url($endpoint)] : [];
    $parameters = oauthParameters(oauthChallenge($verifier), [
        ...$resource,
        'client_id' => $clientId,
        'redirect_uri' => 'https://client.example.test/oauth/callback',
    ]);

    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ])->assertRedirect();
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $exchange = [
        ...$resource,
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => $clientId,
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ];
    $tokens = $this->postJson('/oauth/token', $exchange)->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);

    $call = [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'get_connection'],
    ];
    $this->withToken($tokens->json('access_token'))->postJson($endpoint, $call)->assertOk()
        ->assertJsonPath('result.structuredContent.organization_name', 'Selected workspace')
        ->assertJsonStructure(['result' => ['structuredContent' => ['search' => ['enabled']]]]);
    if ($resource !== []) {
        $this->postJson('/mcp', $call)->assertUnauthorized();
        $refresh = [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens->json('refresh_token'),
        ];
        $this->postJson('/oauth/token', [...$refresh, 'resource' => url('/mcp')])
            ->assertBadRequest()->assertJsonPath('error', 'invalid_target');
        $rotated = $this->postJson('/oauth/token', $refresh)->assertOk();
        $this->withToken($rotated->json('access_token'))->postJson($endpoint, $call)->assertOk()
            ->assertJsonPath('result.structuredContent.organization_name', 'Selected workspace');
        $this->postJson('/mcp', $call)->assertUnauthorized();

        $authorization = $this->post('/oauth/authorize', [
            ...$parameters,
            'decision' => 'approve',
            'team' => $team->slug,
        ])->assertRedirect();
        parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $secondGrant);
        $this->postJson('/oauth/token', [...$exchange, 'code' => $secondGrant['code'], 'resource' => url('/mcp')])
            ->assertBadRequest()->assertJsonPath('error', 'invalid_target');
    } else {
        $rotated = $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens->json('refresh_token'),
            'resource' => url('/mcp'),
        ])->assertOk();
        $this->withToken($rotated->json('access_token'))->postJson('/mcp', $call)->assertOk()
            ->assertJsonPath('result.structuredContent.organization_name', 'Selected workspace');
    }
})->with(['existing MCP client' => '/mcp', 'ChatGPT' => '/mcp/chatgpt']);

test('rejects a redirect URI that was not registered for the client', function () {
    $client = OAuthClient::factory()->create([
        'redirect_uris' => ['https://agent.acme.test/oauth/callback'],
    ]);

    $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'client_id' => $client->client_id,
        'redirect_uri' => 'https://agent.acme.test/other',
    ])))
        ->assertStatus(400)
        ->assertInertia(fn ($page) => $page
            ->component('oauth/invalid-request')
            ->where('field', 'redirect_uri'));
});

test('rejects a client impersonation that pairs client A with client B redirect metadata', function () {
    $clientA = OAuthClient::factory()->create([
        'redirect_uris' => ['https://agent-a.example.test/oauth/callback'],
    ]);
    $clientB = OAuthClient::factory()->create([
        'redirect_uris' => ['https://agent-b.example.test/oauth/callback'],
    ]);

    $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'client_id' => $clientA->client_id,
        'redirect_uri' => $clientB->redirect_uris[0],
    ])))
        ->assertStatus(400)
        ->assertInertia(fn ($page) => $page
            ->component('oauth/invalid-request')
            ->where('field', 'redirect_uri'));
});

test('dynamic registration cannot overwrite an existing client identifier or metadata', function () {
    $existing = OAuthClient::factory()->create([
        'client_id' => 'client-owned-by-a',
        'client_name' => 'Existing Client',
        'redirect_uris' => ['https://existing.example.test/callback'],
    ]);

    $response = $this->postJson('/oauth/register', [
        'client_id' => $existing->client_id,
        'client_name' => 'Impersonating Client',
        'redirect_uris' => ['https://attacker.example.test/callback'],
    ])->assertCreated();

    expect($response->json('client_id'))->not->toBe($existing->client_id)
        ->and($existing->refresh()->client_name)->toBe('Existing Client')
        ->and($existing->redirect_uris)->toBe(['https://existing.example.test/callback']);
});

test('requires a safe redirect URI and S256 PKCE', function () {
    // These assert the validation error rather than the redirect: an
    // unauthenticated request redirects either way, so `assertRedirect` alone
    // passed whether the URI was accepted or refused.
    $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'redirect_uri' => 'https://evil.example/callback',
    ])))
        ->assertStatus(400)
        ->assertInertia(fn ($page) => $page
            ->component('oauth/invalid-request')
            ->where('field', 'redirect_uri'));

    $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'redirect_uri' => 'javascript:alert(1)',
    ])))
        ->assertStatus(400)
        ->assertInertia(fn ($page) => $page
            ->component('oauth/invalid-request')
            ->where('field', 'redirect_uri'));

    $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'code_challenge_method' => 'plain',
    ])))
        ->assertStatus(400)
        ->assertInertia(fn ($page) => $page
            ->component('oauth/invalid-request')
            ->where('field', 'code_challenge'));
});

test('rejects a redirect URI that is not registered for the client', function () {
    // The authorization code would otherwise be delivered to whatever host the
    // requester named.
    $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'redirect_uri' => 'https://attacker.example/oauth/callback',
    ])))
        ->assertStatus(400)
        ->assertInertia(fn ($page) => $page
            ->component('oauth/invalid-request')
            ->where('field', 'redirect_uri'));
});

test('the retired artfct-cli client id is no longer accepted', function () {
    // It was an unregistered, loopback-only client anyone could name. Only
    // registered clients exist now.
    $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'client_id' => 'artfct-cli',
    ])))
        ->assertStatus(400)
        ->assertInertia(fn ($page) => $page
            ->component('oauth/invalid-request')
            ->where('field', 'redirect_uri'));
});

test('issues no authorization code for an unregistered redirect', function () {
    // The full attack needs an authenticated approval, so this is the half the
    // unauthenticated test above cannot speak to. approve() validates the
    // request before it mints anything, so the attack dies before a code
    // exists: none is written and the attacker's host is never handed one.
    // Asserted as a thrown exception because a ValidationException on this
    // route renders as a redirect, which no status code can distinguish from
    // the successful redirect the vulnerable code produced.
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);

    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($user)->postJson('/oauth/authorize', [
        ...oauthParameters(oauthChallenge(str_repeat('v', 64)), [
            'redirect_uri' => 'https://evil.example/callback',
        ]),
        'decision' => 'approve',
        'team' => $team->slug,
    ]))->toThrow(ValidationException::class, 'The redirect URI is not allowed.');
});

test('rejects a redirect URI that PHP and browsers parse differently', function () {
    // parse_url reads this as host 127.0.0.1 (loopback); a browser reads host
    // evil.example and hands the authorization code to it. A loopback rule
    // cannot rest on parse_url's host while the browser decides the
    // destination, so the raw string is matched instead.
    $redirectUri = 'http://evil.example\@127.0.0.1/cb';
    // Stored directly: registration refuses this URI, but a row written before
    // that rule existed must not be honoured either.
    oauthTestClient([$redirectUri]);

    $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'redirect_uri' => $redirectUri,
    ])))
        ->assertStatus(400)
        ->assertInertia(fn ($page) => $page
            ->component('oauth/invalid-request')
            ->where('field', 'redirect_uri'));

    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);

    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($user)->postJson('/oauth/authorize', [
        ...oauthParameters(oauthChallenge(str_repeat('v', 64)), ['redirect_uri' => $redirectUri]),
        'decision' => 'approve',
        'team' => $team->slug,
    ]))->toThrow(ValidationException::class, 'The redirect URI is not allowed.');
});

test('rejects a redirect URI carrying userinfo or a fragment', function (string $redirectUri) {
    oauthTestClient([$redirectUri]);

    $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'redirect_uri' => $redirectUri,
    ])))
        ->assertStatus(400)
        ->assertInertia(fn ($page) => $page
            ->component('oauth/invalid-request')
            ->where('field', 'redirect_uri'));
})->with([
    'userinfo only, which the old three-key guard let through' => ['http://127.0.0.1@evil.example/cb'],
    'fragment, which RFC 6749 section 3.1.2 forbids' => ['https://evil.example/cb#@127.0.0.1'],
]);

test('refuses to register a redirect URI carrying userinfo or a fragment', function (string $redirectUri) {
    // This is the branch the three-key guard actually governed. It was an &&
    // in disguise -- isset($parts['user'], $parts['pass'], $parts['fragment'])
    // -- so a URI carrying only `user` satisfied none of it and was stored.
    $response = $this->postJson('/oauth/register', [
        'client_name' => 'Sketchy Agent',
        'redirect_uris' => [$redirectUri],
    ]);

    expect($response->status())->toBe(400)
        ->and($response->json('error'))->toBe('invalid_client_metadata');
})->with([
    'plain userinfo' => ['https://evil.example@127.0.0.1/cb'],
    'userinfo plus a raw backslash' => ['https://evil.example\@127.0.0.1/cb'],
    'fragment' => ['https://evil.example/cb#frag'],
]);

test('accepts a registered loopback redirect URI for a native client', function () {
    // A native app redirects to a loopback address; the rule must not cut it
    // off.
    $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge', [
        'redirect_uri' => 'http://127.0.0.1:43123/oauth/callback',
    ])))->assertRedirect(route('login'))->assertSessionHasNoErrors();
});

test('rejects approval when the consent form parameters were modified', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);

    $parameters = oauthParameters(oauthChallenge(str_repeat('v', 64)));

    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($user)->postJson('/oauth/authorize', [
        ...$parameters,
        'scope' => 'artifacts:delete',
        'team' => $team->slug,
        'decision' => 'approve',
    ]))->toThrow(ValidationException::class, 'This authorization request is stale or has been modified. Start the connection again.');
});

test('redirects unauthenticated clients through the normal login flow', function () {
    $response = $this->get('/oauth/authorize?'.http_build_query(oauthParameters('challenge')));

    $response->assertRedirect(route('login'));
    expect(session()->get('_previous.url'))->toContain('/oauth/authorize');
});

test('approves a PKCE request and redeems its code once', function () {
    $verifier = str_repeat('v', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier));
    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query($parameters))
        ->assertOk()
        ->assertInertia(fn (AssertableJson $page) => $page
            ->component('oauth/authorize')
            ->where('clientId', 'test-native-client')
            ->where('userName', $user->name)
            ->where('team.slug', $team->slug));

    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);

    $authorization->assertRedirect();
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['state'])->toBe('state-123')->and($query['code'])->toBeString();

    $token = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ]);

    $token->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('organization', $team->slug)
        ->assertJsonPath('organization_name', $team->name)
        ->assertJsonPath('scope', 'artifacts:read artifacts:deploy')
        ->assertJsonStructure(['access_token', 'expires_in', 'refresh_token', 'refresh_token_expires_in']);
    expect(OrgToken::query()->where('team_id', $team->id)->count())->toBe(1);

    $this->withToken($token->json('access_token'))
        ->getJson('/oauth/organizations')
        ->assertOk()
        ->assertJsonPath('organizations.0.slug', $team->slug)
        ->assertJsonPath('organizations.0.role', 'admin')
        ->assertJsonPath('organizations.0.selected', true);

    $refreshToken = $token->json('refresh_token');
    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $refreshToken,
        'client_id' => 'test-native-client',
    ]);

    $refreshed->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('organization', $team->slug)
        ->assertJsonPath('organization_name', $team->name)
        ->assertJsonPath('scope', 'artifacts:read artifacts:deploy')
        ->assertJsonStructure(['access_token', 'refresh_token', 'expires_in']);
    expect(OAuthRefreshToken::query()->where('team_id', $team->id)->count())->toBe(2)
        ->and(OAuthRefreshToken::query()->where('team_id', $team->id)->whereNotNull('revoked_at')->count())->toBe(1);

    $this->withToken($refreshed->json('access_token'))
        ->getJson('/oauth/organizations')
        ->assertOk();

    $this->travel(31)->seconds();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $refreshToken,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(OAuthRefreshToken::query()->where('team_id', $team->id)->whereNotNull('revoked_at')->count())->toBe(2)
        ->and(OrgToken::query()->where('team_id', $team->id)->whereNotNull('revoked_at')->count())->toBe(2);

    $this->postJson('/oauth/revoke', [
        'token' => $refreshed->json('refresh_token'),
        'token_type_hint' => 'refresh_token',
        'client_id' => 'test-native-client',
    ])->assertOk();

    expect(OAuthRefreshToken::query()->where('team_id', $team->id)->whereNotNull('revoked_at')->count())->toBe(2);

    $this->postJson('/oauth/revoke', [
        'token' => $refreshed->json('access_token'),
        'token_type_hint' => 'access_token',
        'client_id' => 'test-native-client',
    ])->assertOk();

    expect(OrgToken::query()->where('team_id', $team->id)->whereNotNull('revoked_at')->count())->toBe(2);

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $refreshToken,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
});

test('keeps an MCP session active when OAuth refresh rotates its access token', function () {
    $verifier = str_repeat('v', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();
    $initialToken = $issued->json('access_token');
    $initialClaims = OrgJwtService::default()->verify($initialToken);
    $initialize = $this->withToken($initialToken)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'refresh-session-test', 'version' => '1.0.0'],
        ],
    ])->assertOk();
    $sessionId = (string) $initialize->headers->get('MCP-Session-Id');
    $connectionId = McpConnection::query()
        ->where('credential_jti', $initialClaims['jti'])
        ->value('public_id');

    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $issued->json('refresh_token'),
        'client_id' => 'test-native-client',
    ])->assertOk();
    $refreshedClaims = OrgJwtService::default()->verify($refreshed->json('access_token'));

    expect($refreshedClaims['jti'])->not->toBe($initialClaims['jti'])
        ->and(McpConnection::query()->where('credential_jti', $refreshedClaims['jti'])->value('public_id'))
        ->toBe($connectionId);

    $this->withHeaders([
        'Authorization' => 'Bearer '.$refreshed->json('access_token'),
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk()->assertJsonPath('result.tools.0.name', 'deploy_artifact');
});

test('does not mint a token with an invalid verifier', function () {
    $verifier = str_repeat('v', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Viewer]);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier), ['scope' => 'artifacts:read']);
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => str_repeat('x', 64),
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(Cache::has('oauth:authorization-code:'.hash('sha256', $query['code'])))->toBeFalse();
});

test('logs why a token request was rejected without exposing the code or verifier', function () {
    $verifier = str_repeat('v', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Viewer]);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier), ['scope' => 'artifacts:read']);
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    Log::spy();

    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => 'http://localhost:9/other',
        'code_verifier' => $verifier,
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertStatus(400);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'oauth.token_rejected'
        && $context['reason'] === 'client_or_redirect_mismatch'
        && $context['presented_redirect_uri'] === 'http://localhost:9/other'
        && ! in_array($query['code'], $context, true)
        && ! in_array($verifier, $context, true))->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'oauth.token_rejected'
        && $context['reason'] === 'code_unknown_or_used')->once();
});

test('does not mint mutation scopes for a viewer', function (string $mutationScope) {
    $verifier = str_repeat('v', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Viewer]);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier), [
        'scope' => $mutationScope,
    ]);
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_scope');

    expect(OrgToken::query()->where('team_id', $team->id)->exists())->toBeFalse();
})->with(['artifacts:deploy', 'data:write']);

test('denying a request returns an OAuth error without issuing a code', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);

    $parameters = oauthParameters(oauthChallenge(str_repeat('v', 64)));
    $response = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'deny',
        'team' => $team->slug,
    ]);

    $response->assertRedirect();
    parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['error'])->toBe('access_denied')->and($query)->not->toHaveKey('code');
});

test('returns OAuth JSON errors for malformed token requests', function () {
    $response = $this->postJson('/oauth/token', [])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('non-browser OAuth endpoints are exempt from CSRF', function (string $uri) {
    app()['env'] = 'local';

    expect($this->postJson($uri, [])->getStatusCode())->not->toBe(419);
})->with(['/oauth/token', '/oauth/revoke', '/oauth/register']);

test('the consent approval stays protected by CSRF', function () {
    app()['env'] = 'local';

    $this->actingAs(User::factory()->create())->post('/oauth/authorize', [])->assertStatus(419);
});

test('the path-suffixed protected-resource document names the same authorization server and only exists for the MCP resource', function () {
    config([
        'services.org_jwt.issuer' => 'https://artfct.dev',
        'services.oauth.issuer' => 'https://staging.example.test',
    ]);

    $this->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('resource', url('/mcp'))
        ->assertJsonPath('authorization_servers.0', 'https://staging.example.test');

    $this->getJson('/.well-known/oauth-protected-resource/anything-else')->assertNotFound();
});

test('browser-based MCP clients can reach discovery, registration, token and MCP endpoints cross-origin', function () {
    $origin = 'http://localhost:6274';

    foreach (['/.well-known/oauth-protected-resource/mcp', '/.well-known/oauth-authorization-server'] as $uri) {
        $this->withHeaders(['Origin' => $origin])->get($uri)
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    foreach (['/oauth/register', '/oauth/token', '/oauth/revoke', '/mcp'] as $uri) {
        $this->withHeaders([
            'Origin' => $origin,
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'authorization,content-type,mcp-protocol-version',
        ])->call('OPTIONS', $uri)
            ->assertSuccessful()
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    $this->withHeaders(['Origin' => $origin])->postJson('/mcp', [])
        ->assertUnauthorized()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeader('Access-Control-Expose-Headers');

    expect($this->withHeaders(['Origin' => $origin])->get('/oauth/authorize')->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
    expect($this->withHeaders(['Origin' => $origin])->get('/login')->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
});

test('non-localhost web connectors are permitted by MCP origin validation on /mcp and /mcp/chatgpt', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);

    $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Origin' => 'https://claude.ai',
    ])
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-11-25'],
        ])
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('result.protocolVersion', '2025-11-25');

    $this->flushHeaders()
        ->withHeaders(['Origin' => 'https://chatgpt.com'])
        ->postJson('/mcp/chatgpt', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-11-25'],
        ])
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonPath('result.protocolVersion', '2025-11-25');
});

test('the path-inserted authorization-server document is served for the MCP resource only', function () {
    $this->getJson('/.well-known/oauth-authorization-server/mcp')->assertOk()->assertJsonPath('code_challenge_methods_supported.0', 'S256');
    $this->getJson('/.well-known/oauth-authorization-server/other')->assertNotFound();
});

test('the consent page hands the browser to the client callback with a location visit instead of a cross-origin redirect', function () {
    $verifier = str_repeat('i', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    $client = OAuthClient::factory()->create(['client_id' => 'inspector-client', 'redirect_uris' => ['http://localhost:6274/oauth/callback']]);
    $parameters = oauthParameters(oauthChallenge($verifier), ['client_id' => $client->client_id, 'redirect_uri' => 'http://localhost:6274/oauth/callback']);

    foreach (['approve', 'deny'] as $decision) {
        $response = $this->actingAs($user)->withHeaders(['X-Inertia' => 'true'])->post('/oauth/authorize', [
            ...$parameters,
            'decision' => $decision,
            'team' => $team->slug,
        ]);

        $response->assertStatus(409);
        expect($response->headers->get('X-Inertia-Location'))->toStartWith('http://localhost:6274/oauth/callback?')
            ->and($response->headers->get('X-Inertia-Location'))->toContain($decision === 'approve' ? 'code=' : 'error=access_denied');
    }
});
test('an authorize request with no parameters shows an invalid-request page instead of redirecting back', function () {
    $this->from('/somewhere-else')
        ->get('/oauth/authorize')
        ->assertStatus(400)
        ->assertInertia(fn ($page) => $page
            ->component('oauth/invalid-request')
            ->where('field', 'response_type'));
});

test('allows a concurrent refresh with the same client within the grace window without revoking the connection', function () {
    $verifier = str_repeat('g', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $originalRefreshToken = $issued->json('refresh_token');

    $first = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $originalRefreshToken,
        'client_id' => 'test-native-client',
    ])->assertOk();

    $this->travel(3)->seconds();

    $second = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $originalRefreshToken,
        'client_id' => 'test-native-client',
    ])->assertOk();

    expect($second->json('access_token'))->toBe($first->json('access_token'))
        ->and($second->json('refresh_token'))->toBe($first->json('refresh_token'))
        ->and($second->json('organization'))->toBe($team->slug)
        ->and(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(1)
        ->and(OrgToken::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(2)
        ->and(OAuthRefreshToken::query()->where('team_id', $team->id)->count())->toBe(2);

    Http::assertNothingSent();

    $this->withToken($second->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'grace-test', 'version' => '1.0.0'],
        ],
    ])->assertOk();
});

test('revokes the connection and denylists worker tokens when a rotated refresh token is replayed after the grace window', function () {
    $verifier = str_repeat('r', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $originalRefreshToken = $issued->json('refresh_token');

    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $originalRefreshToken,
        'client_id' => 'test-native-client',
    ])->assertOk();

    $this->withToken($refreshed->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'replay-test', 'version' => '1.0.0'],
        ],
    ])->assertOk();

    $this->travel(31)->seconds();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $originalRefreshToken,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(OAuthRefreshToken::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(OrgToken::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0);

    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer test-revocation-secret'));

    $this->withToken($refreshed->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'replay-test', 'version' => '1.0.0'],
        ],
    ])->assertUnauthorized();
});

test('revokes the connection and denylists worker tokens when a rotated refresh token is replayed by a different client within the grace window', function () {
    $verifier = str_repeat('m', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $originalRefreshToken = $issued->json('refresh_token');

    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $originalRefreshToken,
        'client_id' => 'test-native-client',
    ])->assertOk();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $originalRefreshToken,
        'client_id' => 'other-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(OAuthRefreshToken::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(OrgToken::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0);

    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer test-revocation-secret'));

    $this->withToken($refreshed->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'mismatch-test', 'version' => '1.0.0'],
        ],
    ])->assertUnauthorized();
});

test('does not honor the refresh grace window after the connection is explicitly revoked', function () {
    $verifier = str_repeat('e', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $originalRefreshToken = $issued->json('refresh_token');

    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $originalRefreshToken,
        'client_id' => 'test-native-client',
    ])->assertOk();

    $this->postJson('/oauth/revoke', [
        'token' => $refreshed->json('refresh_token'),
        'token_type_hint' => 'refresh_token',
        'client_id' => 'test-native-client',
    ])->assertOk();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $originalRefreshToken,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
});

test('mints 1-hour OAuth access tokens on initial exchange and refresh', function () {
    $verifier = str_repeat('h', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $initialPayload = json_decode((string) base64_decode(strtr(explode('.', $issued->json('access_token'))[1], '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
    expect($issued->json('expires_in'))->toBeGreaterThanOrEqual(3590)->toBeLessThanOrEqual(3600)
        ->and($initialPayload['exp'] - now()->timestamp)->toBeGreaterThanOrEqual(3590)->toBeLessThanOrEqual(3600);

    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $issued->json('refresh_token'),
        'client_id' => 'test-native-client',
    ])->assertOk();

    $refreshedPayload = json_decode((string) base64_decode(strtr(explode('.', $refreshed->json('access_token'))[1], '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
    expect($refreshed->json('expires_in'))->toBeGreaterThanOrEqual(3590)->toBeLessThanOrEqual(3600)
        ->and($refreshedPayload['exp'] - now()->timestamp)->toBeGreaterThanOrEqual(3590)->toBeLessThanOrEqual(3600);
});

test('RUB-674: recovers an unacknowledged refresh hours later without revoking the MCP connection', function () {
    $verifier = str_repeat('a', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $initialize = $this->withToken($issued->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'antigravity-client', 'version' => '1.5.32'],
        ],
    ])->assertOk();
    $sessionId = (string) $initialize->headers->get('MCP-Session-Id');

    $rt1 = $issued->json('refresh_token');

    // Attempt 1: server rotates RT_1 -> (AT_2, RT_2), but client disconnects before receiving response.
    $dropped = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    // 2 hours later (past 30s grace window AND past 1h AT_2 lifetime), client retries RT_1.
    $this->travel(2)->hours();

    $recovered = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    expect($recovered->json('refresh_token'))
        ->not->toBe($rt1)
        ->not->toBe($dropped->json('refresh_token'))
        ->and($recovered->json('access_token'))->not->toBe($dropped->json('access_token'))
        ->and(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(1);

    // Orphaned RT_2 and AT_2 are revoked.
    $orphanedRt = OAuthRefreshToken::query()->where('token_hash', hash('sha256', $dropped->json('refresh_token')))->firstOrFail();
    $orphanedClaims = OrgJwtService::default()->verify($dropped->json('access_token'));
    $orphanedAt = OrgToken::query()->where('jti', $orphanedClaims['jti'])->firstOrFail();
    expect($orphanedRt->revoked_at)->not->toBeNull()
        ->and($orphanedAt->revoked_at)->not->toBeNull();

    // The recovered access token continues the existing MCP session.
    $this->withHeaders([
        'Authorization' => 'Bearer '.$recovered->json('access_token'),
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk()->assertJsonPath('result.tools.0.name', 'deploy_artifact');
});

test('RUB-674: caps unacknowledged recovery at 1 per rotated token and denylists unexpired orphaned access tokens', function () {
    $verifier = str_repeat('b', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $rt1 = $issued->json('refresh_token');

    // Dropped attempt 1 -> (AT_2, RT_2)
    $drop1 = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    // 45 seconds later (past 30s grace, AT_2 still unexpired): 1st unacknowledged recovery succeeds -> (AT_3, RT_3)
    $this->travel(45)->seconds();
    $recovered = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer test-revocation-secret'));

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(1)
        ->and(OAuthRefreshToken::query()->where('token_hash', hash('sha256', $rt1))->value('unacknowledged_recovery_count'))->toBe(1)
        ->and(OAuthRefreshToken::query()->where('token_hash', hash('sha256', $drop1->json('refresh_token')))->value('revoked_at'))->not->toBeNull();

    // Orphaned AT_2 is rejected on /mcp.
    $this->withToken($drop1->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'drop-test', 'version' => '1.0.0'],
        ],
    ])->assertUnauthorized();

    // 1 hour later (past 30s grace): a 2nd unacknowledged recovery on RT_1 exceeds MAX_UNACKNOWLEDGED_RECOVERIES (1)
    // and triggers full replay revocation of the MCP connection.
    $this->travel(1)->hour();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0);
    $this->withToken($recovered->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'drop-test', 'version' => '1.0.0'],
        ],
    ])->assertUnauthorized();
});

test('RUB-674: rejects unacknowledged recovery after 24 hours from revoked_at and revokes the connection', function () {
    $verifier = str_repeat('w', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $rt1 = $issued->json('refresh_token');

    // Initial rotation at t=0 -> sets RT_1.revoked_at = t0; client drops response.
    $dropped = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    // Past the 24-hour ceiling from revoked_at, RT_1 can no longer recover even though RT_2/AT_2 were never used.
    $this->travel(24)->hours();
    $this->travel(1)->second();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(OAuthRefreshToken::query()->where('token_hash', hash('sha256', $dropped->json('refresh_token')))->value('revoked_at'))->not->toBeNull();
});

test('RUB-674: replaying old refresh token after successor refresh token was rotated revokes the connection even within 30s', function () {
    $verifier = str_repeat('c', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $rt1 = $issued->json('refresh_token');
    $rot1 = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    // Legitimate client rotates RT_2 -> RT_3 immediately.
    $rot2 = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rot1->json('refresh_token'),
        'client_id' => 'test-native-client',
    ])->assertOk();

    // Replaying RT_1 even 2 seconds later must NOT reuse grace cache; it must revoke the connection.
    $this->travel(2)->seconds();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0);
    $this->withToken($rot2->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'replay-test', 'version' => '1.0.0'],
        ],
    ])->assertUnauthorized();
});

test('RUB-674: honors 30-second concurrent grace window through the exact 30s boundary even if successor access token was used', function () {
    $this->freezeSecond();
    $verifier = str_repeat('d', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $rt1 = $issued->json('refresh_token');

    $first = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    // Tab A uses AT_2 immediately.
    $this->withToken($first->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'grace-30s-test', 'version' => '1.0.0'],
        ],
    ])->assertOk();

    // At exactly 30 seconds, the cached grace payload is still served (no 1-second TTL boundary mismatch).
    $this->travel(30)->seconds();

    $second = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    expect($second->json('access_token'))->toBe($first->json('access_token'))
        ->and($second->json('refresh_token'))->toBe($first->json('refresh_token'))
        ->and(OrgToken::query()->where('team_id', $team->id)->count())->toBe(2)
        ->and(OAuthRefreshToken::query()->where('team_id', $team->id)->count())->toBe(2);
});

test('RUB-674: logs structured oauth.token_rejected warnings with reason on invalid_grant refresh failures', function () {
    $verifier = str_repeat('l', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    Log::spy();

    // 1. Unknown refresh token
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => str_repeat('z', 96),
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    // 2. Client mismatch on active refresh token
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $issued->json('refresh_token'),
        'client_id' => 'wrong-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    // 3. Revoked MCP connection on active refresh token
    $connection = McpConnection::query()->where('team_id', $team->id)->firstOrFail();
    $connection->forceFill(['revoked_at' => now()])->save();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $issued->json('refresh_token'),
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    // 4. Expired MCP connection on active refresh token
    $connection->forceFill(['revoked_at' => null, 'expires_at' => now()->subMinute()])->save();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $issued->json('refresh_token'),
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    // 5. Expired refresh token
    $connection->forceFill(['expires_at' => null])->save();
    OAuthRefreshToken::query()
        ->where('token_hash', hash('sha256', $issued->json('refresh_token')))
        ->update(['expires_at' => now()->subMinute()]);
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $issued->json('refresh_token'),
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'oauth.token_rejected'
        && ($context['reason'] ?? null) === 'refresh_token_unknown')->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'oauth.token_rejected'
        && ($context['reason'] ?? null) === 'refresh_client_mismatch')->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'oauth.token_rejected'
        && ($context['reason'] ?? null) === 'mcp_connection_revoked')->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'oauth.token_rejected'
        && ($context['reason'] ?? null) === 'mcp_connection_expired')->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'oauth.token_rejected'
        && ($context['reason'] ?? null) === 'refresh_token_expired')->once();
});

test('RUB-674: in-flight MCP call using previous unexpired access token right after refresh preserves the session', function () {
    $verifier = str_repeat('f', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $initialToken = $issued->json('access_token');
    $initialize = $this->withToken($initialToken)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'inflight-race-test', 'version' => '1.0.0'],
        ],
    ])->assertOk();
    $sessionId = (string) $initialize->headers->get('MCP-Session-Id');

    // Refresh moves McpConnection.credential_jti to AT_2.
    $refreshed = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $issued->json('refresh_token'),
        'client_id' => 'test-native-client',
    ])->assertOk();
    $refreshedClaims = OrgJwtService::default()->verify($refreshed->json('access_token'));

    // An in-flight /mcp call carrying the previous unexpired AT_1 must succeed with 200 OK
    // and must NOT create a duplicate McpConnection or return 404 session_expired.
    $this->withHeaders([
        'Authorization' => 'Bearer '.$initialToken,
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk()->assertJsonPath('result.tools.0.name', 'deploy_artifact');

    expect(McpConnection::query()->where('team_id', $team->id)->count())->toBe(1)
        ->and(McpConnection::query()->where('team_id', $team->id)->value('credential_jti'))->toBe($refreshedClaims['jti']);

    // Subsequent call with AT_2 also succeeds on the same session.
    $this->withHeaders([
        'Authorization' => 'Bearer '.$refreshed->json('access_token'),
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk()->assertJsonPath('result.tools.0.name', 'deploy_artifact');

    // If the connection expires after refresh, an in-flight call with AT_1 is still rejected.
    McpConnection::query()->where('team_id', $team->id)->update(['expires_at' => now()->subMinute()]);
    $this->withHeaders([
        'Authorization' => 'Bearer '.$initialToken,
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 4,
        'method' => 'tools/list',
        'params' => [],
    ])->assertUnauthorized()->assertJsonPath('error', 'MCP connection expired');
});

test('RUB-674: replaying an orphaned refresh token or retrying from a different client triggers replay revocation', function () {
    $verifier = str_repeat('o', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $rt1 = $issued->json('refresh_token');
    $dropped = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    // Recover RT_1 after 2 hours, orphaning RT_2.
    $this->travel(2)->hours();
    $recovered = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    // Replaying the orphaned RT_2 must revoke the entire connection.
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $dropped->json('refresh_token'),
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0);
    $this->withToken($recovered->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'orphan-replay', 'version' => '1.0.0'],
        ],
    ])->assertUnauthorized();
});

test('RUB-674: different client cannot recover an unacknowledged refresh hours later', function () {
    $verifier = str_repeat('x', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $rt1 = $issued->json('refresh_token');
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    $this->travel(2)->hours();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'attacker-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0);
});

test('RUB-674: grace cache miss within 30s recovers when successor is unused and logs refresh_grace_cache_miss when successor was already used', function () {
    $verifier = str_repeat('k', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $rt1 = $issued->json('refresh_token');
    $first = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    // Flush cache within 30s while successor is still unused -> recovers cleanly via acknowledge-on-use.
    Cache::flush();
    $recovered = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();
    expect($recovered->json('refresh_token'))->not->toBe($first->json('refresh_token'));

    // Now use the new access token, flush cache within 30s, and retry RT_1 -> logs refresh_grace_cache_miss without revoking connection.
    $this->withToken($recovered->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'cache-miss-test', 'version' => '1.0.0'],
        ],
    ])->assertOk();

    Cache::flush();
    Log::spy();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'oauth.token_rejected'
        && ($context['reason'] ?? null) === 'refresh_grace_cache_miss')->once();
    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(1);
});

test('RUB-674: end-to-end MCP OAuth lifecycle survives dropped refresh, in-flight old-JWT race, and still blocks post-acknowledgement replay', function () {
    $verifier = str_repeat('e', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    // 1. Dynamic client registration + PKCE authorize + token exchange.
    $registered = $this->postJson('/oauth/register', [
        'client_name' => 'Antigravity E2E Client',
        'redirect_uris' => ['http://127.0.0.1:49152/callback'],
    ])->assertCreated();
    $clientId = $registered->json('client_id');

    $parameters = oauthParameters(oauthChallenge($verifier), [
        'client_id' => $clientId,
        'redirect_uri' => 'http://127.0.0.1:49152/callback',
    ]);
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => $clientId,
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    // 2. Initialize MCP session and call a tool.
    $init = $this->withToken($issued->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'antigravity-client', 'version' => '2.41.1'],
        ],
    ])->assertOk();
    $sessionId = (string) $init->headers->get('MCP-Session-Id');

    // 3. Dropped refresh (client disconnects before receiving RT_2/AT_2), while an in-flight
    //    MCP call carrying AT_1 arrives right after the server rotated McpConnection.credential_jti.
    $rt1 = $issued->json('refresh_token');
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => $clientId,
    ])->assertOk();

    $this->withHeaders([
        'Authorization' => 'Bearer '.$issued->json('access_token'),
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk()->assertJsonPath('result.tools.0.name', 'deploy_artifact');

    // 4. 2 hours later, client wakes up with RT_1 and retries refresh -> succeeds!
    $this->travel(2)->hours();
    $recovered = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => $clientId,
    ])->assertOk();

    // 5. Client uses recovered AT_3 on the same MCP session -> acknowledges rotation.
    $this->withHeaders([
        'Authorization' => 'Bearer '.$recovered->json('access_token'),
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk()->assertJsonPath('result.tools.0.name', 'deploy_artifact');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(1);

    // 6. After 31s, replaying RT_1 triggers full replay revocation because AT_3 was used.
    $this->travel(31)->seconds();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => $clientId,
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0);
    $this->withHeaders([
        'Authorization' => 'Bearer '.$recovered->json('access_token'),
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 4,
        'method' => 'tools/list',
        'params' => [],
    ])->assertUnauthorized();
});

test('RUB-674: revoking an unacknowledged rotated refresh token revokes the connection and blocks later recovery', function () {
    $verifier = str_repeat('r', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $rt1 = $issued->json('refresh_token');

    // Dropped refresh: server rotates RT_1 -> (AT_2, RT_2), client still only holds RT_1.
    $dropped = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    // Client logs out and revokes the only refresh token it has (RT_1).
    $this->postJson('/oauth/revoke', [
        'token' => $rt1,
        'token_type_hint' => 'refresh_token',
        'client_id' => 'test-native-client',
    ])->assertOk();

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(OAuthRefreshToken::query()->where('token_hash', hash('sha256', $dropped->json('refresh_token')))->value('revoked_at'))->not->toBeNull();

    // Neither RT_1 nor orphaned RT_2 can recover or mint tokens after revoke.
    $this->travel(2)->hours();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    // Second revoke is an idempotent no-op.
    $this->postJson('/oauth/revoke', [
        'token' => $rt1,
        'token_type_hint' => 'refresh_token',
        'client_id' => 'test-native-client',
    ])->assertOk();
});

test('RUB-674: unacknowledged recovery on a legacy refresh token reuses the created connection and respects connection expiry', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $rawLegacyRt = str_repeat('m', 96);
    OAuthRefreshToken::factory()->create([
        'team_id' => $team->id,
        'user_id' => $user->id,
        'mcp_connection_id' => null,
        'client_id' => 'test-native-client',
        'token_hash' => hash('sha256', $rawLegacyRt),
        'scopes' => ['artifacts:read'],
        'expires_at' => now()->addDays(30),
    ]);

    // First refresh creates McpConnection C_1, then drops before client reads response.
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rawLegacyRt,
        'client_id' => 'test-native-client',
    ])->assertOk();

    expect(McpConnection::query()->where('team_id', $team->id)->count())->toBe(1);
    $connectionId = McpConnection::query()->where('team_id', $team->id)->value('id');

    // 2 hours later, client retries legacy RT_1 -> must reuse C_1 instead of creating a duplicate C_2.
    $this->travel(2)->hours();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rawLegacyRt,
        'client_id' => 'test-native-client',
    ])->assertOk();

    expect(McpConnection::query()->where('team_id', $team->id)->count())->toBe(1)
        ->and(McpConnection::query()->where('team_id', $team->id)->value('id'))->toBe($connectionId);

    // If C_1 expires, retrying legacy RT_1 must be rejected rather than minting a fresh connection.
    McpConnection::query()->whereKey($connectionId)->update(['expires_at' => now()->subMinute()]);
    $this->travel(2)->hours();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rawLegacyRt,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->count())->toBe(1);
});

test('RUB-674: persists revocation retry when worker denylist fails during unacknowledged recovery', function () {
    $verifier = str_repeat('w', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config([
        'services.org_jwt.revocation_write_secret' => 'test-revocation-secret',
        'services.worker.base_url' => 'https://worker.example.test',
    ]);
    Http::fake([
        'https://worker.example.test/*' => Http::response(['error' => 'unavailable'], 500),
    ]);

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $rt1 = $issued->json('refresh_token');
    $dropped = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();
    $orphanedClaims = OrgJwtService::default()->verify($dropped->json('access_token'));

    // 45 seconds later (past 30s grace, AT_2 still unexpired): worker returns 500 -> retry row persisted.
    $this->travel(45)->seconds();
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    expect(DB::table('org_token_revocation_retries')
        ->where('jti_hash', hash('sha256', $orphanedClaims['jti']))
        ->exists())->toBeTrue();
});

test('RUB-674: blocks unacknowledged recovery when team switched to Polis SSO', function () {
    $verifier = str_repeat('p', 64);
    $user = User::factory()->create();
    $team = Team::factory()->create(['auth_mode' => AuthMode::AuthKit]);
    $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->switchTeam($team);
    configureSigning(testSigningKey());
    config(['services.org_jwt.revocation_write_secret' => 'test-revocation-secret']);
    Http::fake();

    $parameters = oauthParameters(oauthChallenge($verifier));
    $authorization = $this->actingAs($user)->post('/oauth/authorize', [
        ...$parameters,
        'decision' => 'approve',
        'team' => $team->slug,
    ]);
    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $parameters['redirect_uri'],
        'code_verifier' => $verifier,
    ])->assertOk();

    $rt1 = $issued->json('refresh_token');
    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertOk();

    // Admin switches team to Polis SSO before client retries dropped refresh.
    $team->forceFill(['auth_mode' => AuthMode::Polis])->save();
    $this->travel(2)->hours();

    Log::spy();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $rt1,
        'client_id' => 'test-native-client',
    ])->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    expect(McpConnection::query()->where('team_id', $team->id)->whereNull('revoked_at')->count())->toBe(0);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'oauth.token_rejected'
        && ($context['reason'] ?? null) === 'authkit_refresh_on_polis_team')->once();
});
