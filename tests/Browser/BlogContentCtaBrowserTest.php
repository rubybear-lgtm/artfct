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

/**
 * @param  list<string>  $selectors
 * @return array{persistence: string|null, loaded: bool, events: list<array{event: string, properties: array<string, mixed>}>}
 */
function contentCtaEventsAfterClicking(string $path, array $selectors): array
{
    enableBlogContentCtaAnalytics();

    $page = visit($path)->assertNoJavaScriptErrors()->wait(1);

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

    $page->script('(() => {
  for (const selector of '.json_encode($selectors, JSON_THROW_ON_ERROR).') {
    const link = document.querySelector(selector);
    if (!link) {
      throw new Error("Missing " + selector);
    }
    link.addEventListener("click", (event) => event.preventDefault(), { once: true });
    link.click();
  }
})()');

    $page->wait(1);

    return $page->script(<<<'JS'
(() => ({
  persistence: window.posthog?.config?.persistence ?? null,
  loaded: Boolean(window.posthog && window.posthog.__loaded),
  events: (window.__posthogEvents || []).filter(
    (event) => event.event === 'content_cta_clicked',
  ),
}))()
JS);
}

test('blog pages count connect, sign-up and GitHub clicks but not sign-in', function (string $path, array $selectors, array $kinds) {
    $state = contentCtaEventsAfterClicking($path, $selectors);

    expect($state['loaded'])->toBeTrue()
        ->and($state['persistence'])->toBe('memory')
        ->and(array_column(array_column($state['events'], 'properties'), 'destination_kind'))->toBe($kinds);

    foreach ($state['events'] as $event) {
        expect($event['properties']['source_path'])->toBe($path)
            ->and($event['properties']['destination'])->not->toContain('?');
    }
})->with([
    'article' => [
        '/blog/artfct-pstack',
        [
            'main a[href*="/connect"]',
            '[data-testid="site-account-cta"]',
            '[data-testid="site-signin"]',
            'main a[href*="screen_hint=sign-up"]',
            'main a[href*="github.com/artfct-dev/artfct-pstack"]',
        ],
        ['connect', 'signup', 'signup', 'github'],
    ],
    'index' => [
        '/blog',
        [
            'header a[href$="/connect"]',
            '[data-testid="site-account-cta"]',
            '[data-testid="site-signin"]',
            'footer a[href*="github.com"]',
        ],
        ['connect', 'signup', 'github'],
    ],
]);

test('navigating from the blog index to an article does not double-count a GitHub click', function () {
    enableBlogContentCtaAnalytics();

    $page = visit('/blog')->assertNoJavaScriptErrors()->wait(1);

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
  const github = document.querySelector('footer a[href*="github.com"]');
  if (!github) {
    throw new Error('Missing footer GitHub link');
  }
  github.addEventListener('click', (event) => event.preventDefault(), { once: true });
  github.click();
})()
JS);
    $page->wait(1);

    $afterIndex = $page->script(<<<'JS'
(() => (window.__posthogEvents || []).filter((event) => event.event === 'content_cta_clicked').length)()
JS);

    $page->click('a[href*="/blog/artfct-pstack"]');
    $page->assertPathIs('/blog/artfct-pstack')->assertNoJavaScriptErrors()->wait(2);

    $page->script(<<<'JS'
(() => {
  const github = document.querySelector('main a[href*="github.com/artfct-dev/artfct-pstack"]');
  if (!github) {
    throw new Error('Missing article GitHub link');
  }
  github.addEventListener('click', (event) => event.preventDefault(), { once: true });
  github.click();
})()
JS);
    $page->wait(1);

    $state = $page->script(<<<'JS'
(() => ({
  persistence: window.posthog?.config?.persistence ?? null,
  kinds: (window.__posthogEvents || [])
    .filter((event) => event.event === 'content_cta_clicked')
    .map((event) => event.properties?.destination_kind ?? null),
}))()
JS);

    expect($afterIndex)->toBe(1)
        ->and($state['persistence'])->toBe('memory')
        ->and($state['kinds'])->toBe(['github', 'github']);
});
