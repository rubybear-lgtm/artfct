<?php

use App\Enums\LicenseStatus;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\EnterpriseLicenseService;
use App\Services\Billing\MemberCap;
use App\Services\Billing\OrgLimitsWriter;
use App\Services\Billing\PlanGate;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function makeEd25519Keypair(): array
{
    $pair = sodium_crypto_sign_keypair();

    return [
        'public' => base64_encode(sodium_crypto_sign_publickey($pair)),
        'secret' => base64_encode(sodium_crypto_sign_secretkey($pair)),
    ];
}

test('offline Ed25519 license verifies all states and fails closed on tampering', function () {
    $keys = makeEd25519Keypair();
    $otherKeys = makeEd25519Keypair();
    $svc = new EnterpriseLicenseService($keys['public']);

    // Unconfigured (open-core).
    $unconfigured = $svc->verify('');
    expect($unconfigured->status)->toBe(LicenseStatus::Unconfigured);
    expect($unconfigured->allowsPublish())->toBeTrue();
    expect($unconfigured->hasFeature('sso_scim'))->toBeFalse();

    // Valid token.
    $validToken = $svc->sign([
        'org' => 'acme',
        'features' => ['sso_scim', 'regulated_mode', 'siem_export', 'retention_legal_hold'],
        'max_builders' => 25,
        'exp' => now()->addDays(60)->timestamp,
    ], $keys['secret']);
    $valid = $svc->verify($validToken);
    expect($valid->status)->toBe(LicenseStatus::Valid);
    expect($valid->maxBuilders)->toBe(25);
    expect($valid->allowsPublish())->toBeTrue();
    expect($valid->hasFeature('sso_scim'))->toBeTrue();
    expect($valid->hasFeature('siem_export'))->toBeTrue();
    expect($valid->hasFeature('unknown_feature'))->toBeFalse();

    // Tampered payload fails closed.
    $parts = explode('.', $validToken);
    $tamperedPayload = rtrim(strtr(base64_encode(json_encode([
        'org' => 'acme',
        'features' => ['*'],
        'max_builders' => 9999,
        'exp' => now()->addYears(10)->timestamp,
    ])), '+/', '-_'), '=');
    expect($svc->verify("{$parts[0]}.{$tamperedPayload}.{$parts[2]}")->status)
        ->toBe(LicenseStatus::Invalid);

    // Wrong public key fails closed.
    expect((new EnterpriseLicenseService($otherKeys['public']))->verify($validToken)->status)
        ->toBe(LicenseStatus::Invalid);

    // Future nbf, non-string features, non-positive max_builders, and non-base64url chars all fail closed.
    $futureToken = $svc->sign([
        'org' => 'acme',
        'features' => ['sso_scim'],
        'nbf' => now()->addDay()->timestamp,
        'exp' => now()->addDays(60)->timestamp,
    ], $keys['secret']);
    expect($svc->verify($futureToken)->status)->toBe(LicenseStatus::Invalid);

    $badFeaturesToken = $svc->sign([
        'org' => 'acme',
        'features' => ['sso_scim', 123],
        'exp' => now()->addDays(60)->timestamp,
    ], $keys['secret']);
    expect($svc->verify($badFeaturesToken)->status)->toBe(LicenseStatus::Invalid);

    $badBuildersToken = $svc->sign([
        'org' => 'acme',
        'features' => ['sso_scim'],
        'max_builders' => 0,
        'exp' => now()->addDays(60)->timestamp,
    ], $keys['secret']);
    expect($svc->verify($badBuildersToken)->status)->toBe(LicenseStatus::Invalid);

    expect($svc->verify("{$parts[0]}.{$parts[1]}.{$parts[2]}=")->status)
        ->toBe(LicenseStatus::Invalid);

    // Grace period (<30d expired): banner shown, enterprise features and publish allowed.
    $graceToken = $svc->sign([
        'org' => 'acme',
        'features' => ['sso_scim', 'siem_export'],
        'exp' => now()->subDays(10)->timestamp,
    ], $keys['secret']);
    $grace = $svc->verify($graceToken);
    expect($grace->status)->toBe(LicenseStatus::GracePeriod);
    expect($grace->daysRemaining)->toBeGreaterThanOrEqual(19)->toBeLessThanOrEqual(21);
    expect($grace->allowsPublish())->toBeTrue();
    expect($grace->hasFeature('sso_scim'))->toBeTrue();
    expect($grace->toInertiaArray()['showBanner'])->toBeTrue();

    // Expired (>30d): publish soft-gated, features denied, invalid/expired never allows publish.
    $expiredToken = $svc->sign([
        'org' => 'acme',
        'features' => ['sso_scim', 'siem_export'],
        'exp' => now()->subDays(35)->timestamp,
    ], $keys['secret']);
    $expired = $svc->verify($expiredToken);
    expect($expired->status)->toBe(LicenseStatus::Expired);
    expect($expired->allowsPublish())->toBeFalse();
    expect($expired->hasFeature('sso_scim'))->toBeFalse();
    expect($expired->toInertiaArray()['showBanner'])->toBeTrue();
});

test('PlanGate, MemberCap, OrgLimitsWriter, and Inertia honor self-hosted license states while reads remain open', function () {
    $keys = makeEd25519Keypair();
    $svc = new EnterpriseLicenseService($keys['public']);
    app()->instance(EnterpriseLicenseService::class, $svc);
    $admin = User::factory()->create();
    $team = Team::factory()->create([
        'owner_user_id' => $admin->id,
        'plan' => Plan::Team,
    ]);
    Membership::create(['team_id' => $team->id, 'user_id' => $admin->id, 'role' => TeamRole::Admin]);
    $admin->forceFill(['current_team_id' => $team->id])->save();

    $graceToken = $svc->sign([
        'org' => $team->slug,
        'features' => ['sso_scim', 'retention_legal_hold'],
        'max_builders' => 42,
        'exp' => now()->subDays(5)->timestamp,
    ], $keys['secret']);

    config([
        'artfct.self_hosted' => true,
        'artfct.license.token' => $graceToken,
    ]);

    expect(PlanGate::hasFeature($team, 'sso_scim'))->toBeTrue();
    expect(PlanGate::hasFeature($team, 'siem_export'))->toBeFalse();
    expect(PlanGate::canPublish($team))->toBeTrue();
    expect(MemberCap::maxHumans($team))->toBe(42);

    // Grace banner is shared to admin.
    $this->actingAs($admin)
        ->get(route('teams.edit', ['team' => $team->slug]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('selfHosted', true)
            ->where('license.status', 'grace_period')
            ->where('license.showBanner', true));

    // Expire past 30 days: new publishes soft-gated, OrgLimitsWriter pushes read_only=true, reads still work.
    $expiredToken = $svc->sign([
        'org' => $team->slug,
        'features' => ['sso_scim'],
        'exp' => now()->subDays(45)->timestamp,
    ], $keys['secret']);
    config(['artfct.license.token' => $expiredToken]);

    expect(PlanGate::canPublish($team))->toBeFalse();
    expect(PlanGate::hasFeature($team, 'sso_scim'))->toBeFalse();

    $pushedReadOnly = null;
    Http::fake([
        'https://worker.test/v1/internal/org-limits' => function (Request $request) use (&$pushedReadOnly) {
            $pushedReadOnly = $request['read_only'];

            return Http::response(['ok' => true], 200);
        },
    ]);
    $writer = new OrgLimitsWriter('https://worker.test', 'lim-secret');
    expect($writer->push($team))->toBeTrue();
    expect($pushedReadOnly)->toBeTrue();

    // Existing team/artifact read pages remain accessible with expired license.
    $this->actingAs($admin)
        ->get(route('teams.edit', ['team' => $team->slug]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('license.status', 'expired')
            ->where('license.showBanner', true));
});

test('an operator cannot supply the key that verifies their own license or stretch the grace period', function () {
    $keys = makeEd25519Keypair();
    $selfSigned = (new EnterpriseLicenseService($keys['public']))->sign([
        'features' => ['*'],
        'exp' => now()->addYears(10)->timestamp,
    ], $keys['secret']);
    $environment = [
        'ARTFCT_LICENSE_KEY' => $selfSigned,
        'ARTFCT_LICENSE_PUBLIC_KEY' => $keys['public'],
        'ARTFCT_LICENSE_GRACE_DAYS' => '36500',
    ];

    foreach ($environment as $name => $value) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    try {
        config(['artfct' => require config_path('artfct.php')]);
    } finally {
        foreach (array_keys($environment) as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    config(['artfct.self_hosted' => true]);

    expect(config('artfct.license'))->toBe(['token' => $selfSigned]);
    expect(app(EnterpriseLicenseService::class)->current()->status)->toBe(LicenseStatus::Invalid);
    expect(PlanGate::hasFeature(Team::factory()->create(), 'sso_scim'))->toBeFalse();
});

test('the grace period is thirty days', function () {
    $keys = makeEd25519Keypair();
    $svc = new EnterpriseLicenseService($keys['public']);
    $expiredFor = fn (int $days): string => $svc->sign([
        'features' => ['sso_scim'],
        'exp' => now()->subDays($days)->timestamp,
    ], $keys['secret']);

    expect($svc->verify($expiredFor(29))->status)->toBe(LicenseStatus::GracePeriod);
    expect($svc->verify($expiredFor(31))->status)->toBe(LicenseStatus::Expired);
});
