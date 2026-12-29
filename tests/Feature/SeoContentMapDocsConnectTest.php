<?php

use App\Services\Blog\BlogContent;
use App\Support\AiToolSetup;
use Inertia\Testing\AssertableInertia as Assert;

test('docs page acts as an internal-link hub with plugin heading, 6 blog guides, connect links, and support link', function () {
    $this->get(route('docs'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('docs')
            ->has('contract.paths')
            ->has('setup.guides'));

    $docsSource = file_get_contents(resource_path('js/pages/docs.tsx'));
    $main = str($docsSource)->after('<main')->before('</main>')->toString();
    $normalizedMain = preg_replace('/\s+/', ' ', $main);
    $compactMain = preg_replace('/\s+/', '', $main);

    // fo-37 + ml-04: dedicated Agent Plugins install heading linking directly to artfct-plugin-v1-5.
    expect($normalizedMain)
        ->toContain('id="install-artfct-plugin"')
        ->toContain('Install the Artfct plugin across Agent Plugins clients')
        ->and($compactMain)
        ->toContain("blogRoutes.show('artfct-plugin-v1-5').url");

    // rec-02 + fo-39: 6 key blog guides linked contextually inside <main>.
    $requiredBlogSlugs = [
        'artfct-plugin-v1-5',
        'share-claude-code-codex-output-with-team',
        'share-github-copilot-output-with-team',
        'what-is-an-ai-artifact',
        'artfct-pstack',
        'artfct-vs-your-ai-tools-own-sharing',
    ];

    $blog = app(BlogContent::class);

    foreach ($requiredBlogSlugs as $slug) {
        expect($compactMain)->toMatch("/blogRoutes\\.show\\('".preg_quote($slug, '/')."',?\\)\\.url/")
            ->and($blog->find($slug))->not->toBeNull("Missing blog post for slug {$slug}");
    }

    // rec-02 + fo-39: key /connect/* links inside <main>.
    foreach ([
        'connect-claude-code',
        'connect-codex',
        'connect-cursor',
        'connect-vscode',
        'connect-copilot',
        'connect-antigravity',
        'connect-claude',
        'connect-chatgpt',
        'connect-other',
    ] as $toolId) {
        expect($compactMain)->toMatch("/connectRoutes\\.show\\('".preg_quote($toolId, '/')."',?\\)\\.url/");
    }

    expect($compactMain)
        ->toContain('connectRoutes.index().url')
        // rec-08: rescue /support orphan inside <main> troubleshooting section.
        ->toContain('support.url()')
        // rec-claude-04 deferred: REST API stays on /docs.
        ->toContain('<OpenApiReference');
});

test('connect detail pages expose tool-matched blog reading links in main', function (string $tool, array $expectedSlugs) {
    $response = $this->get(route('connect.show', ['tool' => $tool]))->assertOk();

    $reading = collect($response->inertiaProps('reading'));
    $slugs = $reading->pluck('slug')->all();

    foreach ($expectedSlugs as $slug) {
        expect($slugs)->toContain($slug);
    }

    $blog = app(BlogContent::class);
    foreach ($slugs as $slug) {
        expect($blog->find($slug))->not->toBeNull("Reading slug {$slug} does not resolve to a real blog post");
    }
})->with([
    'claude code (ml-07)' => [
        'connect-claude-code',
        ['share-claude-code-codex-output-with-team', 'artfct-plugin-v1-5', 'what-is-an-ai-artifact'],
    ],
    'codex (ml-07)' => [
        'connect-codex',
        ['share-claude-code-codex-output-with-team', 'artfct-plugin-v1-5', 'what-is-an-ai-artifact'],
    ],
    'copilot' => [
        'connect-copilot',
        ['share-github-copilot-output-with-team', 'artfct-plugin-v1-5', 'what-is-an-ai-artifact'],
    ],
    'vscode' => [
        'connect-vscode',
        ['share-github-copilot-output-with-team', 'artfct-plugin-v1-5', 'what-is-an-ai-artifact'],
    ],
    'antigravity' => [
        'connect-antigravity',
        ['share-github-copilot-output-with-team', 'artfct-plugin-v1-5', 'what-is-an-ai-artifact'],
    ],
    'cursor (ml-08)' => [
        'connect-cursor',
        ['artfct-plugin-v1-5', 'what-is-an-ai-artifact'],
    ],
]);

test('every connect guide links what-is-an-ai-artifact and plugin guides link artfct-plugin-v1-5', function () {
    $guides = AiToolSetup::forCurrentEnvironment()->guides();
    $blog = app(BlogContent::class);

    foreach ($guides as $guide) {
        $response = $this->get(route('connect.show', ['tool' => $guide['id']]))->assertOk();
        $reading = collect($response->inertiaProps('reading'));
        $slugs = $reading->pluck('slug')->all();

        expect($slugs)->toContain('what-is-an-ai-artifact')
            ->and($reading->firstWhere('slug', 'what-is-an-ai-artifact')['title'])
            ->toBe('What is an AI artifact? Definition and examples');

        if (str_starts_with($guide['method'], 'Plugin')) {
            expect($slugs)->toContain('artfct-plugin-v1-5');
        }

        foreach ($slugs as $slug) {
            expect($blog->find($slug))->not->toBeNull();
        }
    }

    $showSource = preg_replace('/\s+/', ' ', file_get_contents(resource_path('js/pages/connect-show.tsx')));

    expect($showSource)
        ->toContain('reading.map((post)')
        ->toContain('blogRoutes.show(post.slug).url');
});

test('connect-other uses natural casing in both page title and H1', function () {
    $this->get(route('connect.show', ['tool' => 'connect-other']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('connect-show')
            ->where('meta.title', 'Connect any other agent to Artfct'));

    $showSource = preg_replace('/\s+/', ' ', file_get_contents(resource_path('js/pages/connect-show.tsx')));

    expect($showSource)
        ->toContain("guide.id === 'connect-other'")
        ->toContain("'any other agent'")
        ->toContain("what \${guide.id === 'connect-other' ? 'your agent' : name} publishes");
});

test('connect hub exposes crawlable guide links for all agents including newly submitted guides', function () {
    $newlySubmitted = [
        'connect-copilot',
        'connect-openclaw',
        'connect-devin',
        'connect-perplexity',
        'connect-kiro',
    ];

    $response = $this->get(route('connect.index'))->assertOk();
    $cardIds = collect($response->inertiaProps('guides'))->pluck('id')->all();

    foreach ($newlySubmitted as $toolId) {
        expect($cardIds)->toContain($toolId);
        $this->get(route('connect.show', ['tool' => $toolId]))->assertOk();
    }

    $indexSource = preg_replace('/\s+/', ' ', file_get_contents(resource_path('js/pages/connect-index.tsx')));

    expect($indexSource)
        ->toContain('href={connectRoutes.show(guide.id).url}')
        ->toContain("blogRoutes.show('artfct-plugin-v1-5').url")
        ->toContain("blogRoutes.show('ai-artifact-management')");
});

test('llms.txt and llms-full.txt include artfct-pstack with upstream provenance', function () {
    config(['app.url' => 'https://artfct.dev']);

    $llms = $this->get('/llms.txt')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->getContent();

    expect($llms)
        ->toContain('artfct-pstack')
        ->toContain('(https://artfct.dev/blog/artfct-pstack)')
        ->toContain('upstream pstack')
        ->toContain('not official pstack')
        ->toContain('AI artifact management')
        ->toContain('(https://artfct.dev/blog/ai-artifact-management)');

    $llmsFull = $this->get('/llms-full.txt')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->getContent();

    expect($llmsFull)
        ->toContain('### Verification proof with artfct-pstack')
        ->toContain('https://artfct.dev/blog/artfct-pstack')
        ->toContain('https://github.com/artfct-dev/artfct-pstack')
        ->toContain('https://github.com/cursor/plugins/tree/main/pstack')
        ->toContain('Lauren Tan')
        ->toContain('not official pstack')
        ->toContain('### AI artifact management')
        ->toContain('https://artfct.dev/blog/ai-artifact-management');
});
