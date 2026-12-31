<?php

/**
 * Blog posts emit content_cta_clicked for connect, signup/trial, and GitHub
 * links without switching PostHog off memory persistence.
 */
function enableBlogContentCtaAnalytics(): void
{
    config([
        'analytics.enabled' => true,
        'analytics.api_key' => 'phc_test_blog_cta',
        'analytics.host' => 'https://us.i.posthog.com',
        'analytics.environment' => 'testing',
    ]);
}

test('blog post captures content_cta_clicked for connect, signup, and GitHub links', function () {
    enableBlogContentCtaAnalytics();

    $page = visit('/blog/artfct-pstack')
        ->assertNoJavaScriptErrors()
        ->assertSee('artfct-pstack')
        ->wait(1);

    $page->page()->context()->addInitScript(<<<'JS'
(() => {
  window.__posthogEvents = [];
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
    $page->assertNoJavaScriptErrors()->wait(2);

    $page->script(<<<'JS'
(() => {
  const click = (selector) => {
    const el = document.querySelector(selector);
    if (!el) {
      throw new Error('Missing ' + selector);
    }
    el.addEventListener('click', (event) => event.preventDefault(), { once: true });
    el.click();
  };

  // Footer connect CTA on the article page.
  click('main a[href*="/connect"]');

  // Site chrome trial / signup CTA.
  click('[data-testid="site-account-cta"]');

  // Returning users signing in are not a signup.
  click('[data-testid="site-signin"]');

  // A sign-up link inside an article, as artfct-pstack.md uses.
  click('main a[href*="screen_hint=sign-up"]');

  // Inject a GitHub CTA so the test does not depend on markdown link order.
  const github = document.createElement('a');
  github.id = 'test-github-cta';
  github.href = 'https://github.com/artfct-dev/artfct-pstack';
  github.textContent = 'GitHub';
  document.querySelector('main')?.appendChild(github);
  click('#test-github-cta');

  return {
    persistence: window.posthog?.config?.persistence ?? null,
    eventNames: (window.__posthogEvents || []).map((event) => event.event),
  };
})()
JS);

    $page->wait(1);

    $state = $page->script(<<<'JS'
(() => {
  const events = (window.__posthogEvents || []).filter(
    (event) => event.event === 'content_cta_clicked',
  );
  return {
    persistence: window.posthog?.config?.persistence ?? null,
    loaded: Boolean(window.posthog && window.posthog.__loaded),
    events,
  };
})()
JS);

    $kinds = collect($state['events'])
        ->map(fn (array $event): ?string => $event['properties']['destination_kind'] ?? null)
        ->filter()
        ->values()
        ->all();

    expect($state['loaded'])->toBeTrue()
        ->and($state['persistence'])->toBe('memory')
        ->and($state['events'])->not->toBeEmpty()
        ->and($kinds)->toBe(['connect', 'signup', 'signup', 'github']);

    foreach ($state['events'] as $event) {
        expect($event['properties']['source_path'] ?? null)->toBe('/blog/artfct-pstack')
            ->and($event['properties']['destination'] ?? null)->not->toContain('?');
    }
});
