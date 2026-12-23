<?php

use App\Services\Blog\BlogContent;
use App\Support\AiToolSetup;
use App\Support\LandingAnswers;
use App\Support\PublicPricing;
use Inertia\Ssr\Gateway;
use Inertia\Ssr\Response as SsrResponse;
use Inertia\Testing\AssertableInertia;

/**
 * @return list<array<string, mixed>>
 */
function allStructuredData(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

    return array_map(
        fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR),
        $matches[1] ?? [],
    );
}

/**
 * @return array<string, mixed>
 */
function siteStructuredData(string $html): array
{
    return allStructuredData($html)[0] ?? [];
}

test('the homepage meta names AI artifacts and shared context for agents', function () {
    test()->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('meta.title', 'Artfct: shared context and AI artifacts for every agent')
            ->where('meta.description', fn (string $description): bool => str_contains($description, 'Claude, Cursor, Codex and ChatGPT')));
});

test('the homepage links every setup guide and the three newest posts', function () {
    $guideIds = collect(AiToolSetup::forCurrentEnvironment()->guides())->pluck('id')->all();
    $newestSlugs = collect(app(BlogContent::class)->all())->take(3)->pluck('slug')->all();

    test()->get(route('home'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('agentSetupPrompt', AiToolSetup::forCurrentEnvironment()->agentSetupPrompt())
            ->where('connectGuides', fn ($guides): bool => collect($guides)->pluck('id')->all() === $guideIds)
            ->where('latestPosts', fn ($posts): bool => collect($posts)->pluck('slug')->all() === $newestSlugs));

    expect($guideIds)->toContain('connect-claude-code', 'connect-cursor', 'connect-chatgpt');
    expect($newestSlugs)->toHaveCount(3);
});

test('structured data names Artfct with WebApplication, SoftwareApplication and Organization', function () {
    $html = test()->get(route('home'))->getContent();
    $data = siteStructuredData($html);
    $byType = collect($data['@graph'])->keyBy('@type');

    expect($byType['WebApplication']['name'])->toBe('Artfct')
        ->and($byType['WebApplication']['alternateName'])->toBe('Artfct AI artifacts')
        ->and($byType['WebApplication']['description'])->toContain('each other’s work')
        ->and($byType['SoftwareApplication']['name'])->toBe('Artfct')
        ->and($byType['SoftwareApplication']['applicationCategory'])->toBe('DeveloperApplication')
        ->and(collect($byType['SoftwareApplication']['offers'])->pluck('price')->all())
        ->toBe(['0', '5', '50', '49', '490'])
        ->and($byType['Organization']['name'])->toBe('Artfct');

    $schemas = collect(allStructuredData($html))->keyBy(fn (array $item): string => $item['@type'] ?? 'graph');
    expect($schemas->has('BreadcrumbList'))->toBeFalse()
        ->and($schemas->has('FAQPage'))->toBeTrue()
        ->and($schemas['FAQPage']['mainEntity'])->toHaveCount(count(LandingAnswers::ITEMS))
        ->and($schemas['FAQPage']['mainEntity'][0]['name'])->toBe('What is Artfct?');
});

test('blog posts emit FAQPage and BreadcrumbList structured data alongside BlogPosting', function () {
    $html = test()->get(route('blog.show', ['slug' => 'artfct-pstack']))->getContent();
    $schemas = collect(allStructuredData($html))->keyBy(fn (array $item): string => $item['@type'] ?? 'graph');

    expect($schemas->has('BlogPosting'))->toBeTrue()
        ->and($schemas->has('FAQPage'))->toBeTrue()
        ->and($schemas->has('BreadcrumbList'))->toBeTrue();

    $faq = $schemas['FAQPage'];
    expect($faq['mainEntity'])->not->toBeEmpty()
        ->and($faq['mainEntity'][0]['@type'])->toBe('Question')
        ->and($faq['mainEntity'][0]['name'])->toBe('Why do artifacts matter so much in pstack?')
        ->and($faq['mainEntity'][0]['acceptedAnswer']['@type'])->toBe('Answer')
        ->and($faq['mainEntity'][0]['acceptedAnswer']['text'])->not->toContain('<p>');

    $breadcrumbs = $schemas['BreadcrumbList']['itemListElement'];
    expect($breadcrumbs)->toHaveCount(3)
        ->and($breadcrumbs[0])->toMatchArray(['position' => 1, 'name' => 'Home', 'item' => rtrim(url('/'), '/').'/'])
        ->and($breadcrumbs[1])->toMatchArray(['position' => 2, 'name' => 'Blog', 'item' => route('blog')])
        ->and($breadcrumbs[2]['position'])->toBe(3)
        ->and($breadcrumbs[2]['name'])->toBe('artfct-pstack: pstack proof your whole team can see');
});

test('inner pages emit BreadcrumbList structured data matching their hierarchy', function (string $url, array $expectedNames) {
    $html = test()->get($url)->getContent();
    $schemas = collect(allStructuredData($html))->keyBy(fn (array $item): string => $item['@type'] ?? 'graph');

    expect($schemas->has('BreadcrumbList'))->toBeTrue();

    $names = collect($schemas['BreadcrumbList']['itemListElement'])->pluck('name')->all();
    expect($names)->toBe($expectedNames);
})->with([
    'docs' => ['/docs', ['Home', 'Documentation']],
    'connect index' => ['/connect', ['Home', 'Connect']],
    'connect claude code' => ['/connect/connect-claude-code', ['Home', 'Connect', 'Claude Code']],
    'blog index' => ['/blog', ['Home', 'Blog']],
    'terms' => ['/terms', ['Home', 'Terms']],
    'privacy' => ['/privacy', ['Home', 'Privacy']],
    'support' => ['/support', ['Home', 'Support']],
]);

test('homepage canonical and og:url include a trailing slash matching the sitemap', function () {
    $html = test()->get(route('home'))->getContent();
    $expectedHome = rtrim(url('/'), '/').'/';

    expect($html)->toContain('<link rel="canonical" href="'.$expectedHome.'" />')
        ->and($html)->toContain('<meta property="og:url" content="'.$expectedHome.'" />');
});

function htmlWithoutInertiaPage(string $html): string
{
    $html = preg_replace('#<script data-page="app" type="application/json">.*?</script>#s', '', $html) ?? $html;

    return preg_replace('#<script[^>]*type="application/(ld\+)?json"[^>]*>.*?</script>#s', '', $html) ?? $html;
}

test('without server rendering the crawler fallback carries the one headline', function () {
    $html = htmlWithoutInertiaPage(test()->get(route('home'))->getContent());

    expect($html)->toContain('id="ssr-fallback"')
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('<h1>Every agent sees what the others made.</h1>')
        ->and($html)->toContain('$5/month or $50/year')
        ->and($html)->toContain('$49/month or $490/year')
        ->and($html)->toContain(PublicPricing::freePlanSummary())
        ->and($html)->not->toContain('export everything any time');
});

test('homepage SSR HTML shows Free limits and both billing periods when the SSR server is available', function () {
    $html = htmlWithoutInertiaPage(test()->get(route('home'))->assertOk()->getContent());

    expect($html)->toContain('data-server-rendered')
        ->and($html)->toContain(PublicPricing::freePlanSummary())
        ->and($html)->toContain('or $50/year (2 months free)')
        ->and($html)->toContain('or $490/year (2 months free)');
})->skip(fn () => getenv('TEST_INERTIA_SSR') !== 'true', 'Needs TEST_INERTIA_SSR=true so feature requests use the Inertia SSR daemon.');

test('homepage Free limits follow billing config', function () {
    config(['billing.plans.free.artifacts_per_month' => 41]);

    $html = htmlWithoutInertiaPage(test()->get(route('home'))->getContent());
    $markdown = test()->get('/', ['Accept' => 'text/markdown'])->getContent();

    expect($html)->toContain('41 artifacts per month')
        ->and($markdown)->toContain('41 artifacts per month')
        ->and($html)->toContain('$50/year')
        ->and($html)->toContain('$490/year');
});

test('with server rendering the crawler fallback is left out', function () {
    app()->instance(Gateway::class, new class implements Gateway
    {
        public function dispatch(array $page): ?SsrResponse
        {
            return new SsrResponse('<title>Rendered</title>', '<div id="app" data-server-rendered="true"><h1>Rendered</h1></div>');
        }
    });

    $html = test()->get(route('home'))->getContent();

    expect($html)->not->toContain('id="ssr-fallback"')
        ->and(substr_count($html, '<h1'))->toBe(1);
});

test('retired posts redirect permanently to the blog', function (string $slug) {
    test()->get("/blog/{$slug}")
        ->assertStatus(301)
        ->assertRedirect('/blog');
})->with(['ai-presentations', 'developer-tools', 'mermaid-diagrams']);

test('current posts are not caught by the retired post redirect', function () {
    $slug = collect(app(BlogContent::class)->all())->first()->slug;

    test()->get("/blog/{$slug}")->assertOk();
});

test('production robots allows AI and search crawlers on the public site while keeping private paths closed', function () {
    app()->detectEnvironment(fn (): string => 'production');

    $robots = test()->get(route('robots'))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->getContent();

    expect($robots)->toContain("User-agent: *\nContent-Signal: search=yes,ai-train=no,use=reference\nAllow: /\nDisallow: /a/\nDisallow: /p/\nDisallow: /v1/\nDisallow: /login\n")
        ->and($robots)->toContain('Sitemap: '.url('/sitemap.xml'))
        ->and($robots)->not->toContain("Disallow: /\n");

    foreach (['GPTBot', 'ClaudeBot', 'anthropic-ai', 'Claude-Web', 'CCBot'] as $crawler) {
        expect($robots)->not->toContain("User-agent: {$crawler}");
    }
});

test('robots outside production asks every crawler to stay out', function () {
    test()->get(route('robots'))
        ->assertOk()
        ->assertSeeText("User-agent: *\nDisallow: /\n", false);
});

test('answers and source links survive without client javascript', function () {
    $html = $this->get('/')->assertOk()->getContent();
    $markdown = $this->get('/', ['Accept' => 'text/markdown'])->assertOk()->getContent();
    $guide = $this->get('/llms-full.txt')->assertOk()->getContent();
    $fallback = str($html)->after('id="ssr-fallback"')->before('</div>')->toString();

    foreach (['What is Artfct?', 'Claude and Cursor', 'artifact and version', 'MCP Apps', 'does not publish your chat history'] as $phrase) {
        expect($fallback)->toContain($phrase)
            ->and($markdown)->toContain($phrase)
            ->and($guide)->toContain($phrase);
    }

    expect($fallback)->toContain(route('connect.show', 'connect-claude'), route('docs'))
        ->and($html)->toContain('rel="alternate" type="text/markdown"')
        ->and($this->get('/llms.txt')->getContent())->toContain('/#questions');

    $nodes = collect(siteStructuredData($html)['@graph'])->keyBy('@type');
    expect($nodes['WebPage']['mainEntity']['@id'])->toBe($nodes['WebApplication']['@id'])
        ->and($nodes['WebApplication']['publisher']['@id'])->toBe($nodes['Organization']['@id']);
});

test('the production homepage permits indexing and advertises the canonical source', function () {
    app()->detectEnvironment(fn (): string => 'production');

    $expectedHome = rtrim(url('/'), '/').'/';

    $this->get(route('home'))
        ->assertOk()
        ->assertHeaderMissing('X-Robots-Tag')
        ->assertSee('<link rel="canonical" href="'.$expectedHome.'"', false);

    $this->get(route('sitemap'))->assertOk()->assertSee('<loc>'.$expectedHome.'</loc>', false);
});
