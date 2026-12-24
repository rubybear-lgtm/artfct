<?php

use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Rules\PublicHttpsUrl;
use App\Services\Billing\EnterpriseLicenseService;
use App\Services\Polis\RealPolisClient;
use App\Support\SelfHosted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'artfct.self_hosted' => true,
        'services.polis' => ['base_url' => 'https://polis.test', 'api_key' => 'k', 'client_secret_verifier' => 'v', 'webhook_secret' => 'readable-webhook-value', 'private_idp_hosts' => ['idp.corp']],
    ]);
});

/** @return array{0: Team, 1: User} */
function licensedTeam(): array
{
    installLicense();
    $team = Team::factory()->create(['plan' => Plan::Enterprise, 'slug' => 'acme', 'name' => 'Acme']);

    return [$team, memberOfTeam($team, TeamRole::Admin)];
}

function installLicense(): void
{
    $keys = sodium_crypto_sign_keypair();
    $encode = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    $body = $encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT'])).'.'.$encode(json_encode([
        'iss' => 'artfct-license', 'sub' => 'acme', 'iat' => now()->timestamp, 'exp' => now()->addYear()->timestamp, 'features' => ['sso_scim'],
    ]));
    config(['artfct.license.token' => $body.'.'.$encode(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey($keys)))]);
    app()->instance(EnterpriseLicenseService::class, new EnterpriseLicenseService(base64_encode(sodium_crypto_sign_publickey($keys))));
}

test('an admin connects an identity provider from its metadata file or with OpenID Connect', function (array $form, array $sent) {
    [$team, $admin] = licensedTeam();
    Http::fake(['polis.test/api/v1/sso' => Http::response(['clientID' => 'c'])]);

    test()->actingAs($admin)->post(route('teams.authentication.connection.store', $team), $form)->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request): bool => collect($sent)->every(fn (string $value, string $key): bool => $request[$key] === $value)
        && $request['tenant'] === 'acme'
        && $request['defaultRedirectUrl'] === route('sso.authenticate', ['team' => 'acme']));
})->with([
    'metadata file' => [['type' => 'saml_xml', 'metadata_xml' => '<EntityDescriptor/>'], ['encodedRawMetadata' => base64_encode('<EntityDescriptor/>')]],
    'OpenID Connect on a private host the operator named' => [
        ['type' => 'oidc', 'metadata_url' => 'https://idp.corp/.well-known/openid-configuration', 'client_id' => 'artfct', 'client_secret' => 'readable-client-value'],
        ['oidcDiscoveryUrl' => 'https://idp.corp/.well-known/openid-configuration', 'oidcClientId' => 'artfct', 'oidcClientSecret' => 'readable-client-value'],
    ],
]);

test('hosted Artfct ignores the self-hosted ways to connect', function () {
    [$team, $admin] = licensedTeam();
    config(['artfct.self_hosted' => false]);
    Http::fake();

    test()->actingAs($admin)->post(route('teams.authentication.connection.store', $team), ['type' => 'saml_xml', 'metadata_xml' => '<EntityDescriptor/>'])
        ->assertSessionHasErrors('metadata_url');
    test()->actingAs($admin)->post(route('teams.authentication.directory.store', $team))->assertNotFound();
    test()->actingAs($admin)->delete(route('teams.authentication.directory.destroy', $team))->assertNotFound();
    Http::assertNothingSent();
});

test('only a host the operator named may be private, and only when self-hosted', function (bool $selfHosted, string $url, bool $passes) {
    config(['artfct.self_hosted' => $selfHosted]);
    $failed = false;
    (new PublicHttpsUrl(fn (): array => ['10.0.0.8'], SelfHosted::privateIdpHosts()))->validate('metadata_url', $url, function () use (&$failed): void {
        $failed = true;
    });

    expect(! $failed)->toBe($passes);
})->with([
    'named' => [true, 'https://IDP.corp/metadata', true],
    'named, but not https' => [true, 'http://idp.corp/metadata', false],
    'not named' => [true, 'https://db.corp/metadata', false],
    'a subdomain of a named host' => [true, 'https://a.idp.corp/metadata', false],
    'cloud metadata address' => [true, 'https://169.254.169.254/', false],
    'hosted' => [false, 'https://idp.corp/metadata', false],
]);

test('a directory is created once and its token is shown once', function () {
    [$team, $admin] = licensedTeam();
    $row = ['id' => 'd1', 'name' => 'Acme', 'scim' => ['endpoint' => 'https://polis.test/api/scim/v2.0/d1', 'secret' => 'readable-scim-value']];
    $rows = [];
    Http::fake(function (Request $request) use (&$rows, $row) {
        if ($request->method() === 'POST') {
            $rows = [$row];

            return Http::response(['data' => $row]);
        }

        return Http::response(str_contains($request->url(), '/dsync') ? ['data' => $rows] : []);
    });
    $page = fn () => test()->actingAs($admin)->get(route('teams.authentication.show', $team));

    test()->actingAs($admin)->post(route('teams.authentication.directory.store', $team))->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request['webhook_url'] === route('webhooks.polis')
        && $request['webhook_secret'] === 'readable-webhook-value');

    expect($page()->getContent())->toContain('readable-scim-value');
    $later = $page();
    expect($later->getContent())->not->toContain('readable-scim-value');
    $later->assertInertia(fn (Assert $inertia) => $inertia->where('directories', [['name' => 'Acme', 'endpoint' => 'https://polis.test/api/scim/v2.0/d1']]));

    test()->actingAs($admin)->post(route('teams.authentication.directory.store', $team))->assertSessionHasErrors('directory');
});

test('the app and Polis can reach each other on internal addresses while browsers use the public one', function () {
    [$team, $admin] = licensedTeam();
    config(['services.polis.internal_url' => 'http://polis.internal:5225/', 'services.polis.webhook_url' => 'http://web.internal:8080/webhooks/polis']);
    Http::fake([
        'polis.internal:5225/api/v1/dsync*' => fn (Request $request) => Http::response(['data' => $request->method() === 'POST' ? ['id' => 'd1', 'name' => 'Acme', 'scim' => ['endpoint' => 'https://polis.test/api/scim/v2.0/d1', 'secret' => 's']] : []]),
        'polis.internal:5225/api/oauth/token' => Http::response(['access_token' => 'tok']),
        'polis.internal:5225/api/oauth/userinfo' => Http::response(['id' => 'idp-1', 'email' => 'ada@acme.test']),
        '*' => Http::response(null, 500),
    ]);

    test()->actingAs($admin)->post(route('teams.authentication.directory.store', $team))->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['webhook_url'] === 'http://web.internal:8080/webhooks/polis');

    $client = new RealPolisClient;
    expect($client->authorizationUrl('acme', 'artfct', 'https://app.test/callback', 'state'))->toStartWith('https://polis.test/')
        ->and($client->authenticateWithCode('code', 'acme', 'artfct')->email)->toBe('ada@acme.test');

    config(['services.polis.client_secret_verifier' => null]);
    expect(fn () => $client->authenticateWithCode('code', 'acme', 'artfct'))->toThrow(RuntimeException::class);
});

test('removing a directory deletes it at Polis', function () {
    [$team, $admin] = licensedTeam();
    Http::fake(['polis.test/api/v1/dsync/d1' => Http::response(['data' => null]), 'polis.test/api/v1/dsync*' => Http::response(['data' => [['id' => 'd1']]])]);

    test()->actingAs($admin)->delete(route('teams.authentication.directory.destroy', $team))->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === 'https://polis.test/api/v1/dsync/d1');
});

test('directory setup is refused without a license, a role or a webhook secret', function () {
    Http::fake(['polis.test/*' => Http::response(['data' => []])]);
    $team = Team::factory()->create(['plan' => Plan::Enterprise, 'slug' => 'acme']);
    $admin = memberOfTeam($team, TeamRole::Admin);
    test()->actingAs($admin)->post(route('teams.authentication.directory.store', $team))->assertForbidden();

    installLicense();
    test()->actingAs(memberOfTeam($team, TeamRole::Member))->post(route('teams.authentication.directory.store', $team))->assertForbidden();
    test()->actingAs(User::factory()->create())->post(route('teams.authentication.directory.store', $team))->assertForbidden();

    config(['services.polis.webhook_secret' => null]);
    test()->actingAs($admin)->post(route('teams.authentication.directory.store', $team))->assertSessionHasErrors('directory');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});
