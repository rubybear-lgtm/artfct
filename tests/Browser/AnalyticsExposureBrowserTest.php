<?php

use App\Actions\Teams\CreateTeam;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function enableAnalyticsExposureBrowserConfig(): void
{
    config([
        'analytics.enabled' => true,
        'analytics.api_key' => 'phc_test_browser_exposure',
        'analytics.host' => 'https://us.i.posthog.com',
        'analytics.environment' => 'testing',
    ]);
}

function analyticsExposureBrowserState($page): array
{
    return $page->script(<<<'JS'
(() => {
  const ph = window.posthog;
  return {
    hasWindowPosthog: typeof ph !== 'undefined' && ph !== null,
    posthogRequests: performance.getEntriesByType('resource')
      .map((entry) => entry.name)
      .filter((name) => /posthog\.com/i.test(name)),
  };
})()
JS);
}

test('login page with an invited email query does not boot browser analytics', function () {
    enableAnalyticsExposureBrowserConfig();

    $page = visit('/login?screen_hint=sign-up&login_hint=invitee%40example.com')
        ->assertNoJavaScriptErrors()
        ->assertSee('Continue to Artfct')
        ->wait(1);

    $state = analyticsExposureBrowserState($page);

    expect($state['hasWindowPosthog'])->toBeFalse()
        ->and($state['posthogRequests'])->toBeEmpty();
});

test('operator console does not boot browser analytics', function () {
    enableAnalyticsExposureBrowserConfig();

    $staff = User::factory()->create();
    $staff->forceFill(['staff_at' => now()])->save();
    test()->actingAs($staff);

    $page = visit('/ops/health')
        ->assertNoJavaScriptErrors()
        ->wait(1);

    $state = analyticsExposureBrowserState($page);

    expect($state['hasWindowPosthog'])->toBeFalse()
        ->and($state['posthogRequests'])->toBeEmpty();
});

test('app shell boots browser analytics and identifies the signed-in user', function () {
    enableAnalyticsExposureBrowserConfig();

    $user = User::factory()->create();
    $team = app(CreateTeam::class)->handle($user, 'Analytics Team');
    test()->actingAs($user);

    $page = visit(route('dashboard', ['current_team' => $team->slug]))
        ->assertNoJavaScriptErrors()
        ->wait(2);

    $state = $page->script(<<<'JS'
(() => {
  const ph = window.posthog;
  return {
    loaded: Boolean(ph && ph.__loaded),
    distinctId: ph ? ph.get_distinct_id() : null,
  };
})()
JS);

    expect($state['loaded'])->toBeTrue()
        ->and($state['distinctId'])->toBe((string) $user->id);
});
