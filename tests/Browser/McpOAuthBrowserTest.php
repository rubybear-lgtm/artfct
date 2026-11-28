<?php

use App\Actions\Teams\CreateTeam;
use App\Enums\PaymentStatus;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('cancelling OAuth consent returns access denied without an authorization code', function () {
    $user = User::factory()->create();
    $team = app(CreateTeam::class)->handle($user, 'Consent Cancellation');
    test()->actingAs($user);

    $callback = url('/oauth/callback');
    oauthTestClient([$callback]);
    $parameters = http_build_query([
        'response_type' => 'code',
        'client_id' => 'test-native-client',
        'redirect_uri' => $callback,
        'scope' => 'artifacts:read',
        'state' => 'cancel-state',
        'code_challenge' => oauthChallenge(str_repeat('v', 64)),
        'code_challenge_method' => 'S256',
        'team' => $team->slug,
    ]);

    visit('/oauth/authorize?'.$parameters)
        ->assertSee('Test native client wants to connect to Consent Cancellation')
        ->click('Cancel')
        ->assertHostIs('127.0.0.1')
        ->assertPortIs((string) parse_url($callback, PHP_URL_PORT))
        ->assertPathIs('/oauth/callback')
        ->assertQueryStringHas('error', 'access_denied')
        ->assertQueryStringHas('state', 'cancel-state')
        ->assertQueryStringMissing('code');
});

test('OAuth consent identifies the client user workspace and requested scopes', function () {
    $user = User::factory()->create(['name' => 'Consent Reviewer']);
    $team = app(CreateTeam::class)->handle($user, 'Consent Workspace');

    test()->actingAs($user);
    oauthTestClient();

    $parameters = http_build_query([
        'response_type' => 'code',
        'client_id' => 'test-native-client',
        'redirect_uri' => 'http://127.0.0.1:43123/oauth/callback',
        'scope' => 'artifacts:read artifacts:delete usage:read',
        'state' => 'browser-state',
        'code_challenge' => str_repeat('c', 64),
        'code_challenge_method' => 'S256',
        'team' => $team->slug,
    ]);

    visit('/oauth/authorize?'.$parameters)
        ->assertSee('Test native client wants to connect to Consent Workspace')
        ->assertSee('Consent Reviewer')
        ->assertSee('Consent Workspace')
        ->assertSee('Read and search your team\'s shared work')
        ->assertSee('Delete shared work')
        ->assertSee('See workspace limits')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors();
});

test('consent marks a destructive scope and leaves a read-only scope unmarked', function () {
    $user = User::factory()->create(['name' => 'Risk Reviewer']);
    $team = app(CreateTeam::class)->handle($user, 'Risk Workspace');

    test()->actingAs($user);
    oauthTestClient();

    // Both risk levels are on the page at once so the read-only row is
    // checked against a page that is genuinely rendering a warning somewhere
    // else -- a blanket "no warning anywhere" assertion would pass on a
    // consent screen that had lost the marking entirely.
    $parameters = http_build_query([
        'response_type' => 'code',
        'client_id' => 'test-native-client',
        'redirect_uri' => 'http://127.0.0.1:43123/oauth/callback',
        'scope' => 'artifacts:read artifacts:delete',
        'state' => 'risk-state',
        'code_challenge' => str_repeat('c', 64),
        'code_challenge_method' => 'S256',
        'team' => $team->slug,
    ]);

    visit('/oauth/authorize?'.$parameters)
        ->assertCount('@scope-risk-read', 1)
        ->assertCount('@scope-risk-destructive', 1)
        ->assertSeeIn('@scope-risk-read', 'Read and search your team\'s shared work')
        ->assertDontSeeIn('@scope-risk-read', 'Destructive')
        ->assertDontSeeIn('@scope-risk-read', 'Can permanently delete artifacts.')
        ->assertSeeIn('@scope-risk-destructive', 'Delete shared work')
        ->assertSeeIn('@scope-risk-destructive', 'Destructive')
        ->assertSeeIn('@scope-risk-destructive', 'Can permanently delete artifacts.')
        ->assertNoJavaScriptErrors();
});

test('the consent form completes a native client login by handing an authorization code to the loopback callback', function (string $endpoint) {
    $user = User::factory()->create(['name' => 'Native Approver']);
    $team = app(CreateTeam::class)->handle($user, 'Native Workspace');

    test()->actingAs($user);

    // A native client binds 127.0.0.1 on an ephemeral port and sends the
    // resulting loopback redirect URI with a PKCE S256 challenge. This suite
    // already serves the browser from a listening loopback address of its own,
    // so the callback is aimed there: same scheme, host and path shape a native
    // client sends, and a port something actually answers on. A handoff that never
    // happens cannot be mistaken for one that did -- the browser is left on
    // chrome-error://chromewebdata/ when nothing is listening.
    $callback = url('/oauth/callback');
    oauthTestClient([$callback]);
    $callbackPort = (string) parse_url($callback, PHP_URL_PORT);
    $verifier = str_repeat('v', 64);
    $state = 'native-browser-state';
    $resource = $endpoint === '/mcp/chatgpt' ? ['resource' => url($endpoint)] : [];

    $parameters = http_build_query([
        ...$resource,
        'response_type' => 'code',
        'client_id' => 'test-native-client',
        'redirect_uri' => $callback,
        'scope' => 'artifacts:read artifacts:deploy collections:read collections:write usage:read',
        'state' => $state,
        'code_challenge' => oauthChallenge($verifier),
        'code_challenge_method' => 'S256',
        'team' => $team->slug,
    ]);

    $page = visit('/oauth/authorize?'.$parameters)
        ->assertSee('Test native client wants to connect to Native Workspace')
        ->assertSee('Native Workspace')
        ->assertSee('Read and search your team\'s shared work')
        ->assertNoJavaScriptErrors();

    // Everything above passes on a rendered consent screen alone, so the flow
    // is only proven once the form is submitted for real.
    $page->click('Allow access');

    $page->assertHostIs('127.0.0.1')
        ->assertPortIs($callbackPort)
        ->assertPathIs('/oauth/callback')
        ->assertQueryStringHas('state', $state)
        ->assertQueryStringHas('code');

    parse_str((string) parse_url($page->url(), PHP_URL_QUERY), $callbackQuery);

    // Receiving a code is half a login: it is only a real authorization code if
    // the verifier the client never put in a URL completes the PKCE exchange.
    configureSigning(testSigningKey());

    $token = $this->postJson('/oauth/token', [
        ...$resource,
        'grant_type' => 'authorization_code',
        'code' => $callbackQuery['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $callback,
        'code_verifier' => $verifier,
    ])->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('organization', $team->slug)
        ->assertJsonPath('scope', 'artifacts:read artifacts:deploy collections:read collections:write usage:read')
        ->assertJsonStructure(['access_token', 'refresh_token']);

    $this->withToken($token->json('access_token'))->postJson($endpoint, [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'get_connection'],
    ])->assertOk()->assertJsonPath('result.structuredContent.organization_name', 'Native Workspace');
})->with(['existing MCP client' => '/mcp', 'ChatGPT resource' => '/mcp/chatgpt']);

test('an invited Member clicking Allow access is redirected to the client callback with a code that can call MCP', function () {
    // RUB-510: owner on a paid Team plan invites a Member who also has a
    // personal team. The Member signs in, sees consent for the owned workspace,
    // and Allow access must leave /oauth/authorize for the client callback
    // (Inertia answers the XHR with 409 + X-Inertia-Location; the browser
    // follow is what production failed to do).
    $owner = User::factory()->create(['name' => 'Workspace Owner']);
    $team = app(CreateTeam::class)->handle($owner, 'Shared Workspace');
    $team->forceFill([
        'plan' => Plan::Team,
        'payment_status' => PaymentStatus::Active,
        'stripe_subscription_id' => 'sub_browser_team',
    ])->save();

    $member = User::factory()->create([
        'name' => 'Invited Teammate',
        'email' => 'teammate@example.com',
        'terms_version' => config('legal.terms_version'),
        'terms_accepted_at' => now(),
    ]);
    $personalTeam = app(CreateTeam::class)->handle($member, "{$member->name}'s Team", isPersonal: true);

    $invitation = $team->invitations()->create([
        'email' => $member->email,
        'role' => TeamRole::Member,
        'invited_by' => $owner->id,
        'expires_at' => now()->addDays(3),
    ]);
    test()->actingAs($member)->post(route('invitations.accept', $invitation))->assertRedirect();
    $member->switchTeam($personalTeam);

    test()->actingAs($member);

    $callback = url('/oauth/callback');
    oauthTestClient([$callback]);
    $callbackPort = (string) parse_url($callback, PHP_URL_PORT);
    $verifier = str_repeat('m', 64);
    $state = 'member-browser-state';

    $parameters = http_build_query([
        'response_type' => 'code',
        'client_id' => 'test-native-client',
        'redirect_uri' => $callback,
        'scope' => 'artifacts:read artifacts:deploy collections:read collections:write usage:read',
        'state' => $state,
        'code_challenge' => oauthChallenge($verifier),
        'code_challenge_method' => 'S256',
        'team' => $team->slug,
    ]);

    $page = visit('/oauth/authorize?'.$parameters)
        ->assertSee('Test native client wants to connect to Shared Workspace')
        ->assertSee('Invited Teammate')
        ->assertSee('Shared Workspace')
        ->assertNoJavaScriptErrors();

    $page->click('Allow access');

    $page->assertHostIs('127.0.0.1')
        ->assertPortIs($callbackPort)
        ->assertPathIs('/oauth/callback')
        ->assertQueryStringHas('state', $state)
        ->assertQueryStringHas('code');

    parse_str((string) parse_url($page->url(), PHP_URL_QUERY), $callbackQuery);

    configureSigning(testSigningKey());

    $issued = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $callbackQuery['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $callback,
        'code_verifier' => $verifier,
    ])->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('organization', $team->slug)
        ->assertJsonStructure(['access_token', 'refresh_token']);

    $initialize = $this->withToken($issued->json('access_token'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'member-browser-oauth', 'version' => '1.0.0'],
        ],
    ])->assertOk();

    $this->withHeaders([
        'Authorization' => 'Bearer '.$issued->json('access_token'),
        'MCP-Session-Id' => (string) $initialize->headers->get('MCP-Session-Id'),
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk()
        ->assertJsonPath('result.tools.0.name', 'deploy_artifact');
});

test('an invited Member who abandons one authorize URL then Allows a second is redirected with the second state', function () {
    // Fresh production repro (RUB-510): Allow after a second authorize visit
    // reloaded consent with the *first* visit's state/code_challenge. The
    // browser must follow through to the callback carrying only the second
    // state — including across an Inertia same-component navigation that can
    // leave useForm holding the abandoned request.
    $owner = User::factory()->create(['name' => 'Retry Owner']);
    $team = app(CreateTeam::class)->handle($owner, 'Retry Workspace');
    $team->forceFill([
        'plan' => Plan::Team,
        'payment_status' => PaymentStatus::Active,
        'stripe_subscription_id' => 'sub_browser_retry',
    ])->save();

    $member = User::factory()->create([
        'name' => 'Retry Teammate',
        'email' => 'retry-teammate@example.com',
        'terms_version' => config('legal.terms_version'),
        'terms_accepted_at' => now(),
    ]);
    $personalTeam = app(CreateTeam::class)->handle($member, "{$member->name}'s Team", isPersonal: true);
    $invitation = $team->invitations()->create([
        'email' => $member->email,
        'role' => TeamRole::Member,
        'invited_by' => $owner->id,
        'expires_at' => now()->addDays(3),
    ]);
    test()->actingAs($member)->post(route('invitations.accept', $invitation))->assertRedirect();
    $member->switchTeam($personalTeam);
    test()->actingAs($member);

    $callback = url('/oauth/callback');
    oauthTestClient([$callback]);
    $callbackPort = (string) parse_url($callback, PHP_URL_PORT);

    $abandonedVerifier = str_repeat('a', 64);
    $abandonedState = '303218582_2NiJm4ypAbandoned';
    $secondVerifier = str_repeat('b', 64);
    $secondState = 'fresh-second-authorize-state';

    $abandonedParameters = http_build_query([
        'response_type' => 'code',
        'client_id' => 'test-native-client',
        'redirect_uri' => $callback,
        'scope' => 'artifacts:read artifacts:deploy',
        'state' => $abandonedState,
        'code_challenge' => oauthChallenge($abandonedVerifier),
        'code_challenge_method' => 'S256',
        'team' => $team->slug,
    ]);
    $secondParameters = http_build_query([
        'response_type' => 'code',
        'client_id' => 'test-native-client',
        'redirect_uri' => $callback,
        'scope' => 'artifacts:read artifacts:deploy collections:read',
        'state' => $secondState,
        'code_challenge' => oauthChallenge($secondVerifier),
        'code_challenge_method' => 'S256',
        'team' => $team->slug,
    ]);

    $page = visit('/oauth/authorize?'.$abandonedParameters)
        ->assertSee('Retry Workspace')
        ->assertNoJavaScriptErrors();

    $page->navigate('/oauth/authorize?'.$secondParameters)
        ->assertSee('Retry Workspace')
        ->assertQueryStringHas('state', $secondState)
        ->assertNoJavaScriptErrors();

    $page->click('Allow access');

    $page->assertHostIs('127.0.0.1')
        ->assertPortIs($callbackPort)
        ->assertPathIs('/oauth/callback')
        ->assertQueryStringHas('state', $secondState)
        ->assertQueryStringHas('code');

    parse_str((string) parse_url($page->url(), PHP_URL_QUERY), $callbackQuery);
    expect($callbackQuery['state'] ?? null)->toBe($secondState)
        ->and($callbackQuery['state'] ?? null)->not->toBe($abandonedState);

    configureSigning(testSigningKey());

    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $callbackQuery['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $callback,
        'code_verifier' => $secondVerifier,
    ])->assertOk()
        ->assertJsonPath('organization', $team->slug);
});

test('the team owner clicking Allow access remains a working control for the same consent handoff', function () {
    $owner = User::factory()->create(['name' => 'Control Owner']);
    $team = app(CreateTeam::class)->handle($owner, 'Control Workspace');
    $team->forceFill([
        'plan' => Plan::Team,
        'payment_status' => PaymentStatus::Active,
        'stripe_subscription_id' => 'sub_browser_owner',
    ])->save();

    test()->actingAs($owner);

    $callback = url('/oauth/callback');
    oauthTestClient([$callback]);
    $callbackPort = (string) parse_url($callback, PHP_URL_PORT);
    $verifier = str_repeat('o', 64);
    $state = 'owner-control-state';

    $parameters = http_build_query([
        'response_type' => 'code',
        'client_id' => 'test-native-client',
        'redirect_uri' => $callback,
        'scope' => 'artifacts:read artifacts:deploy collections:read collections:write usage:read',
        'state' => $state,
        'code_challenge' => oauthChallenge($verifier),
        'code_challenge_method' => 'S256',
        'team' => $team->slug,
    ]);

    $page = visit('/oauth/authorize?'.$parameters)
        ->assertSee('Test native client wants to connect to Control Workspace')
        ->assertNoJavaScriptErrors();

    $page->click('Allow access');

    $page->assertHostIs('127.0.0.1')
        ->assertPortIs($callbackPort)
        ->assertPathIs('/oauth/callback')
        ->assertQueryStringHas('state', $state)
        ->assertQueryStringHas('code');

    parse_str((string) parse_url($page->url(), PHP_URL_QUERY), $callbackQuery);

    configureSigning(testSigningKey());

    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $callbackQuery['code'],
        'client_id' => 'test-native-client',
        'redirect_uri' => $callback,
        'code_verifier' => $verifier,
    ])->assertOk()
        ->assertJsonPath('organization', $team->slug)
        ->assertJsonStructure(['access_token']);
});
