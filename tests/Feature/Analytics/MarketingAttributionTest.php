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

test('blog landing captures first-touch in the Laravel session without an attribution cookie', function () {
    $response = test()->get('/blog/artfct-pstack?utm_source=linkedin&utm_medium=social&utm_campaign=pstack-launch')
        ->assertOk()
        ->assertCookieMissing('artfct_ft');

    $first = app(FirstTouchAttribution::class)->get();
    expect($first['utm_source'])->toBe('linkedin')
        ->and($first['utm_campaign'])->toBe('pstack-launch')
        ->and($first['landing_path'])->toBe('/blog/artfct-pstack');

    expect(defined(FirstTouchAttribution::class.'::COOKIE_KEY'))->toBeFalse();

    // Later visits must not overwrite the first touch while the session lives.
    test()->get('/?utm_source=should-not-win')->assertOk();
    expect(app(FirstTouchAttribution::class)->get()['utm_source'])->toBe('linkedin')
        ->and(app(FirstTouchAttribution::class)->get()['landing_path'])->toBe('/blog/artfct-pstack');

    // Response must not introduce any new first-party attribution cookie name.
    $cookieNames = collect($response->headers->getCookies())->map->getName()->all();
    expect($cookieNames)->not->toContain('artfct_ft');
});

test('signup while the session is alive attaches blog first-touch to the user and signup event', function () {
    test()->get('/blog/where-pstack-artifacts-live?utm_source=linkedin&utm_medium=social&utm_campaign=pstack-launch')
        ->assertOk();

    $code = FakeAuthKitClient::codeFor(new AuthKitProfile(
        'ext-ft-blog-1',
        'MagicAuth',
        'ft-blog@example.com',
        true,
        'Blog Attr',
        null,
        null,
    ));

    test()->get(route('authenticate', ['code' => $code]))->assertRedirect();

    $user = User::query()->where('email', 'ft-blog@example.com')->firstOrFail();
    expect($user->acquisition['initial_utm_source'] ?? null)->toBe('linkedin')
        ->and($user->acquisition['initial_utm_campaign'] ?? null)->toBe('pstack-launch')
        ->and($user->acquisition['initial_landing_path'] ?? null)->toBe('/blog/where-pstack-artifacts-live');

    /** @var FakeAnalytics $analytics */
    $analytics = app(AnalyticsContract::class);
    $signup = $analytics->eventsNamed(ProductAnalytics::USER_SIGNED_UP)[0];
    expect($signup['properties']['initial_landing_path'])->toBe('/blog/where-pstack-artifacts-live')
        ->and($signup['properties']['$set_once']['initial_utm_source'])->toBe('linkedin');
});

test('first-touch attribution is lost after the Laravel session expires', function () {
    test()->get('/blog/pstack-without-cursor?utm_source=google&utm_medium=organic')
        ->assertOk();

    expect(app(FirstTouchAttribution::class)->get()['landing_path'])->toBe('/blog/pstack-without-cursor');

    test()->flushSession()
        ->get('/docs')
        ->assertOk();

    $afterExpiry = app(FirstTouchAttribution::class)->get();
    expect($afterExpiry['utm_source'] ?? null)->toBeNull()
        ->and($afterExpiry['landing_path'] ?? null)->toBe('/docs');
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
        ->and($source)->not->toContain("persistence: 'cookie'")
        ->and($source)->not->toContain('artfct_ft')
        ->and($source)->not->toContain('localStorage.setItem');

    $blogShow = File::get(base_path('resources/js/pages/blog-show.tsx'));
    $blogIndex = File::get(base_path('resources/js/pages/blog.tsx'));
    expect($blogShow)->toContain('bindContentCtaTracking')
        ->and($blogShow)->toContain('return bindContentCtaTracking();')
        ->and($blogIndex)->toContain('return bindContentCtaTracking();');

    $firstTouch = File::get(base_path('app/Services/Analytics/FirstTouchAttribution.php'));
    expect($firstTouch)->not->toContain('artfct_ft')
        ->and($firstTouch)->not->toContain('Cookie::')
        ->and($firstTouch)->toContain('Session::put');
});
