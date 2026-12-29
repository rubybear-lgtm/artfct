<?php

use App\Contracts\AnalyticsContract;
use App\Models\User;
use App\Services\Analytics\FakeAnalytics;
use App\Services\Analytics\FirstTouchAttribution;
use App\Services\Analytics\ProductAnalytics;
use App\Services\AuthKit\AuthKitProfile;
use App\Services\AuthKit\FakeAuthKitClient;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    config([
        'analytics.enabled' => true,
        'analytics.api_key' => 'phc_test',
        'analytics.environment' => 'local',
        'analytics.internal.team_slugs' => ['ruben-tortoleros-team'],
        'analytics.internal.email_domains' => ['artfct.dev'],
        'analytics.internal.user_ids' => [],
        'services.authkit.dev_login_enabled' => true,
    ]);

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $analytics->reset();
});

test('first-touch capture sets a first-party cookie alongside the session', function () {
    $response = test()->get('/blog/artfct-pstack?utm_source=linkedin&utm_medium=social&utm_campaign=pstack-launch')
        ->assertOk()
        ->assertCookie(FirstTouchAttribution::COOKIE_KEY);

    $first = app(FirstTouchAttribution::class)->get();
    expect($first['utm_source'])->toBe('linkedin')
        ->and($first['utm_campaign'])->toBe('pstack-launch')
        ->and($first['landing_path'])->toBe('/blog/artfct-pstack');

    $cookie = $response->getCookie(FirstTouchAttribution::COOKIE_KEY);
    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax');

    $decoded = json_decode((string) $cookie->getValue(), true);
    expect($decoded['utm_source'])->toBe('linkedin')
        ->and($decoded['landing_path'])->toBe('/blog/artfct-pstack');
});

test('first-touch cookie restores attribution after the Laravel session is cleared', function () {
    $response = test()->get('/blog/pstack-without-cursor?utm_source=google&utm_medium=organic')
        ->assertOk()
        ->assertCookie(FirstTouchAttribution::COOKIE_KEY);

    $cookieValue = (string) $response->getCookie(FirstTouchAttribution::COOKIE_KEY)?->getValue();
    expect($cookieValue)->not->toBe('');

    // Simulate the 120-minute session expiring while the 30-day cookie remains.
    test()->flushSession()
        ->withCookie(FirstTouchAttribution::COOKIE_KEY, $cookieValue)
        ->get('/docs')
        ->assertOk();

    $restored = app(FirstTouchAttribution::class)->get();
    expect($restored['utm_source'])->toBe('google')
        ->and($restored['utm_medium'])->toBe('organic')
        ->and($restored['landing_path'])->toBe('/blog/pstack-without-cursor');

    // A later landing must not overwrite the restored first touch.
    test()->get('/?utm_source=should-not-win')->assertOk();
    expect(app(FirstTouchAttribution::class)->get()['utm_source'])->toBe('google')
        ->and(app(FirstTouchAttribution::class)->get()['landing_path'])->toBe('/blog/pstack-without-cursor');
});

test('first post-expiry request with new UTMs keeps the cookie first touch', function () {
    $response = test()->get('/blog/artfct-pstack?utm_source=linkedin&utm_medium=social&utm_campaign=pstack-launch')
        ->assertOk()
        ->assertCookie(FirstTouchAttribution::COOKIE_KEY);

    $cookieValue = (string) $response->getCookie(FirstTouchAttribution::COOKIE_KEY)?->getValue();

    test()->flushSession()
        ->withCookie(FirstTouchAttribution::COOKIE_KEY, $cookieValue)
        ->get('/?utm_source=should-not-win&utm_medium=paid')
        ->assertOk();

    $restored = app(FirstTouchAttribution::class)->get();
    expect($restored['utm_source'])->toBe('linkedin')
        ->and($restored['utm_campaign'])->toBe('pstack-launch')
        ->and($restored['landing_path'])->toBe('/blog/artfct-pstack');
});

test('a forged plaintext first-touch cookie is ignored after session expiry', function () {
    $forged = json_encode([
        'utm_source' => 'forged',
        'utm_medium' => 'paid',
        'utm_campaign' => 'spoof',
        'utm_content' => null,
        'referrer' => null,
        'landing_path' => '/forged',
    ], JSON_THROW_ON_ERROR);

    test()->flushSession()
        ->withUnencryptedCookie(FirstTouchAttribution::COOKIE_KEY, $forged)
        ->get('/docs')
        ->assertOk();

    $touch = app(FirstTouchAttribution::class)->get();
    expect($touch['utm_source'] ?? null)->toBeNull()
        ->and($touch['landing_path'] ?? null)->toBe('/docs');
});

test('signup after session expiry still attributes from the first-touch cookie', function () {
    $response = test()->get('/blog/where-pstack-artifacts-live?utm_source=linkedin&utm_medium=social&utm_campaign=pstack-launch')
        ->assertOk();

    $cookieValue = (string) $response->getCookie(FirstTouchAttribution::COOKIE_KEY)?->getValue();

    test()->flushSession();

    $code = FakeAuthKitClient::codeFor(new AuthKitProfile(
        'ext-ft-cookie-1',
        'MagicAuth',
        'ft-cookie@example.com',
        true,
        'Cookie Attr',
        null,
        null,
    ));

    test()->withCookie(FirstTouchAttribution::COOKIE_KEY, $cookieValue)
        ->get(route('authenticate', ['code' => $code]))
        ->assertRedirect();

    $user = User::query()->where('email', 'ft-cookie@example.com')->firstOrFail();
    expect($user->acquisition['initial_utm_source'] ?? null)->toBe('linkedin')
        ->and($user->acquisition['initial_utm_campaign'] ?? null)->toBe('pstack-launch')
        ->and($user->acquisition['initial_landing_path'] ?? null)->toBe('/blog/where-pstack-artifacts-live');

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $signup = $analytics->eventsNamed(ProductAnalytics::USER_SIGNED_UP)[0];
    expect($signup['properties']['initial_landing_path'])->toBe('/blog/where-pstack-artifacts-live')
        ->and($signup['properties']['$set_once']['initial_utm_source'])->toBe('linkedin');
});

test('browser analytics keeps memory persistence and defines content_cta_clicked helpers', function () {
    $source = File::get(base_path('resources/js/lib/analytics.ts'));

    expect($source)->toContain("persistence: 'memory'")
        ->and($source)->toContain("person_profiles: 'identified_only'")
        ->and($source)->toContain("export const CONTENT_CTA_CLICKED = 'content_cta_clicked'")
        ->and($source)->toContain('export function classifyContentCtaHref')
        ->and($source)->toContain('export function captureContentCtaClicked')
        ->and($source)->toContain('export function bindContentCtaTracking')
        ->and($source)->toContain("'connect' | 'signup' | 'github'")
        ->and($source)->toContain("path === '/connect'")
        ->and($source)->toContain("path === '/login'")
        ->and($source)->toContain("host === 'github.com'")
        ->and($source)->not->toContain("persistence: 'localStorage'")
        ->and($source)->not->toContain("persistence: 'cookie'");

    $blogShow = File::get(base_path('resources/js/pages/blog-show.tsx'));
    expect($blogShow)->toContain('bindContentCtaTracking')
        ->and($blogShow)->toContain('useEffect(() => bindContentCtaTracking(), [])');
});
