<?php

use App\Support\AiToolSetup;
use App\Support\LandingAnswers;
use App\Support\StructuredData;

/**
 * @return list<array<string, mixed>>
 */
function parseJsonLdBlocks(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

    return array_map(
        fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR),
        $matches[1] ?? [],
    );
}

test('homepage emits valid Organization and WebSite JSON-LD with verified sameAs links and no duplicates', function () {
    $html = test()->get(route('home'))->assertOk()->getContent();
    $blocks = parseJsonLdBlocks($html);

    expect($blocks)->not->toBeEmpty();

    $graphBlock = $blocks[0];
    expect($graphBlock['@context'] ?? null)->toBe('https://schema.org')
        ->and($graphBlock['@graph'] ?? null)->toBeArray();

    $graph = collect($graphBlock['@graph']);

    expect($graph->where('@type', 'Organization')->count())->toBe(1)
        ->and($graph->where('@type', 'WebSite')->count())->toBe(1)
        ->and($graph->where('@type', 'WebPage')->count())->toBe(1)
        ->and($graph->where('@type', 'WebApplication')->count())->toBe(1)
        ->and($graph->where('@type', 'SoftwareApplication')->count())->toBe(1);

    // No separate top-level Organization or WebSite blocks outside the site @graph.
    $topLevelTypes = collect($blocks)->pluck('@type')->filter()->all();
    expect($topLevelTypes)->not->toContain('Organization')
        ->and($topLevelTypes)->not->toContain('WebSite');

    $byType = $graph->keyBy('@type');

    expect($byType['Organization'])->toMatchArray([
        '@type' => 'Organization',
        '@id' => StructuredData::ORGANIZATION_ID,
        'name' => 'Artfct',
        'url' => StructuredData::SITE_URL,
        'description' => LandingAnswers::DESCRIPTION,
        'sameAs' => [
            'https://github.com/artfct-dev',
            'https://github.com/rubybear-lgtm/artfct',
            'https://github.com/artfct-dev/artfct-plugin',
        ],
    ])->and($byType['Organization']['logo'])->toEndWith('/apple-touch-icon.png');

    expect($byType['WebSite'])->toMatchArray([
        '@type' => 'WebSite',
        '@id' => StructuredData::WEBSITE_ID,
        'url' => StructuredData::SITE_URL,
        'name' => 'Artfct',
        'alternateName' => 'Artfct AI artifacts',
        'description' => LandingAnswers::DESCRIPTION,
        'publisher' => ['@id' => StructuredData::ORGANIZATION_ID],
    ]);

    expect($byType['WebPage']['isPartOf']['@id'])->toBe(StructuredData::WEBSITE_ID)
        ->and($byType['WebPage']['mainEntity']['@id'])->toBe(StructuredData::APP_ID);
});

test('Organization sameAs links match the verified repository URLs in server.json and AiToolSetup', function () {
    $serverManifest = json_decode(
        (string) file_get_contents(base_path('server.json')),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $mainRepoUrl = $serverManifest['repository']['url'];
    $pluginRepoUrl = AiToolSetup::forCurrentEnvironment()->pluginRepoUrl();

    expect(StructuredData::ORGANIZATION_SAME_AS)
        ->toContain('https://github.com/artfct-dev')
        ->toContain($mainRepoUrl)
        ->toContain($pluginRepoUrl)
        ->and(array_values(array_unique(StructuredData::ORGANIZATION_SAME_AS)))
        ->toBe(StructuredData::ORGANIZATION_SAME_AS);

    foreach (StructuredData::ORGANIZATION_SAME_AS as $url) {
        expect($url)->toStartWith('https://');
    }
});

test('public marketing pages emit valid sitewide Organization and WebSite JSON-LD without duplication', function (string $path) {
    $html = test()->get($path)->assertOk()->getContent();
    $blocks = parseJsonLdBlocks($html);

    expect($blocks)->not->toBeEmpty();

    $graph = collect($blocks[0]['@graph'] ?? []);

    expect($graph->where('@type', 'Organization')->count())->toBe(1)
        ->and($graph->where('@type', 'WebSite')->count())->toBe(1)
        ->and($graph->firstWhere('@type', 'Organization')['sameAs'] ?? [])->toBe(StructuredData::ORGANIZATION_SAME_AS)
        ->and($graph->firstWhere('@type', 'WebSite')['publisher']['@id'] ?? null)->toBe(StructuredData::ORGANIZATION_ID);

    $topLevelTypes = collect($blocks)->pluck('@type')->filter()->all();
    expect($topLevelTypes)->not->toContain('Organization')
        ->and($topLevelTypes)->not->toContain('WebSite');

    if (str_starts_with($path, '/blog/')) {
        $blogPosting = collect($blocks)->firstWhere('@type', 'BlogPosting');
        expect($blogPosting)->not->toBeNull()
            ->and($blogPosting['author']['@id'] ?? null)->toBe(StructuredData::ORGANIZATION_ID)
            ->and($blogPosting['publisher']['@id'] ?? null)->toBe(StructuredData::ORGANIZATION_ID);
    }
})->with([
    'homepage' => '/',
    'docs' => '/docs',
    'connect hub' => '/connect',
    'connect guide' => '/connect/connect-claude-code',
    'blog index' => '/blog',
    'blog post' => '/blog/artfct-pstack',
    'terms' => '/terms',
    'privacy' => '/privacy',
    'support' => '/support',
]);

test('rec-claude-01: /free permanently redirects to / and is excluded from sitemap.xml', function () {
    test()->get('/free')
        ->assertStatus(301)
        ->assertRedirect('/');

    test()->get('/free/')
        ->assertStatus(301)
        ->assertRedirect('/');

    $sitemap = test()->get(route('sitemap'))
        ->assertOk()
        ->getContent();

    expect($sitemap)->not->toContain('/free')
        ->and($sitemap)->toContain('<loc>'.rtrim(url('/'), '/').'/</loc>');
});
