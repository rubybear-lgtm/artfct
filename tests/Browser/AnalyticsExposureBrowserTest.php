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

    $page = visit(route('dashboard', ['current_team' => $team->slug]).'?fbclid=fbclid-secret')
        ->assertNoJavaScriptErrors()
        ->wait(2);

    $page->page()->context()->addInitScript(<<<'JS'
(() => {
  document.cookie = '_fbp=fb.1.1234567890.987654321; path=/';
  window.__posthogEvents = [];
  window.__posthogRequests = [];

  const bodyToText = (body) => {
    if (typeof body === 'string') return body;
    if (body instanceof URLSearchParams) return body.toString();
    if (body == null) return null;
    try {
      return JSON.stringify(body);
    } catch (e) {
      return null;
    }
  };

  const originalFetch = window.fetch;
  window.fetch = function (input, init) {
    try {
      const url = typeof input === 'string' ? input : input?.url ?? String(input);
      if (String(url).includes('posthog.com')) {
        window.__posthogRequests.push({
          url: String(url),
          body: bodyToText(init?.body),
        });
      }
    } catch (e) {}
    return originalFetch.apply(this, arguments);
  };

  let posthogInstance;
  Object.defineProperty(window, 'posthog', {
    configurable: true,
    get() {
      return posthogInstance;
    },
    set(value) {
      posthogInstance = value;
      value?.on?.('eventCaptured', (event) => {
        window.__posthogEvents.push(event);
      });
    },
  });
})()
JS);

    $page->page()->reload();
    $page->assertNoJavaScriptErrors()
        ->wait(2);

    $state = $page->script(<<<'JS'
(() => {
  const ph = window.posthog;
  return {
    loaded: Boolean(ph && ph.__loaded),
    distinctId: ph ? ph.get_distinct_id() : null,
    events: window.__posthogEvents,
    requests: window.__posthogRequests,
  };
})()
JS);

    $eventsJson = json_encode($state['events']);
    $requestBodies = collect($state['requests'])
        ->pluck('body')
        ->filter(fn ($body): bool => is_string($body))
        ->implode("\n");

    expect($state['loaded'])->toBeTrue()
        ->and($state['distinctId'])->toBe((string) $user->id)
        ->and($state['events'])->not->toBeEmpty()
        ->and($requestBodies)->not->toBeEmpty()
        ->and($eventsJson)->not->toContain('fbclid-secret')
        ->and($eventsJson)->not->toContain('fb.1.1234567890.987654321')
        ->and($eventsJson)->not->toContain('$fbc')
        ->and($eventsJson)->not->toContain('$fbp')
        ->and($requestBodies)->not->toContain('fbclid-secret')
        ->and($requestBodies)->not->toContain('fb.1.1234567890.987654321')
        ->and($requestBodies)->not->toContain('$fbc')
        ->and($requestBodies)->not->toContain('$fbp');
});
