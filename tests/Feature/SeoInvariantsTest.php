<?php

declare(strict_types=1);

use App\Services\Blog\BlogContent;
use App\Support\AiToolSetup;
use App\Support\StructuredData;

/**
 * Extract and strictly parse every `<script type="application/ld+json">` block
 * from an HTML response. Any malformed JSON fails immediately via JSON_THROW_ON_ERROR.
 *
 * @return list<array<string, mixed>>
 */
function seoInvariantJsonLdBlocks(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

    return array_map(
        fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR),
        $matches[1] ?? [],
    );
}

/**
 * Dynamically read every `<loc>` entry from `/sitemap.xml`.
 *
 * @return list<string>
 */
function seoInvariantSitemapLocs(): array
{
    $xml = simplexml_load_string(test()->get(route('sitemap'))->assertOk()->getContent());
    expect($xml)->not->toBeFalse();

    $locs = [];

    foreach ($xml->url as $entry) {
        $locs[] = (string) $entry->loc;
    }

    return $locs;
}

test('every sitemap URL returns HTTP 200 and emits valid Organization and WebSite JSON-LD with zero parse errors', function () {
    $locs = seoInvariantSitemapLocs();

    expect($locs)->not->toBeEmpty()
        ->and(array_values(array_unique($locs)))->toBe($locs);

    foreach ($locs as $loc) {
        $path = parse_url($loc, PHP_URL_PATH) ?: '/';
        $html = $this->get($path)->assertOk()->getContent();
        $blocks = seoInvariantJsonLdBlocks($html);

        expect($blocks)->not->toBeEmpty();

        $nodes = collect($blocks)->flatMap(
            fn (array $block): array => isset($block['@graph']) && is_array($block['@graph'])
                ? $block['@graph']
                : [$block],
        );

        $organizations = $nodes->where('@type', 'Organization')->values();
        $websites = $nodes->where('@type', 'WebSite')->values();

        expect($organizations->count())->toBe(1, "Expected exactly 1 Organization node on {$path}")
            ->and($websites->count())->toBe(1, "Expected exactly 1 WebSite node on {$path}");

        $organization = $organizations->first();
        $website = $websites->first();

        expect($organization['@id'] ?? null)->toBe(StructuredData::ORGANIZATION_ID)
            ->and($organization['sameAs'] ?? null)->toBeArray()
            ->and(count($organization['sameAs'] ?? []))->toBeGreaterThan(0, "Expected non-empty Organization.sameAs on {$path}");

        foreach ($organization['sameAs'] as $sameAsUrl) {
            expect($sameAsUrl)->toBeString()->toStartWith('https://');
        }

        expect($website['@id'] ?? null)->toBe(StructuredData::WEBSITE_ID)
            ->and($website['publisher']['@id'] ?? null)->toBe(StructuredData::ORGANIZATION_ID);
    }
});

test('every published blog post has complete metadata, appears in sitemap.xml, and emits valid BlogPosting JSON-LD linked to #organization', function () {
    $posts = app(BlogContent::class)->all();
    $sitemapLocs = seoInvariantSitemapLocs();

    expect($posts)->not->toBeEmpty();

    foreach ($posts as $post) {
        $expectedLoc = route('blog.show', ['slug' => $post->slug]);

        expect(trim($post->title))->not->toBe('')
            ->and(trim($post->description))->not->toBe('')
            ->and(trim($post->date))->toMatch('/^\d{4}-\d{2}-\d{2}$/')
            ->and($sitemapLocs)->toContain($expectedLoc);

        $html = $this->get('/blog/'.$post->slug)->assertOk()->getContent();
        $blocks = seoInvariantJsonLdBlocks($html);

        $blogPostings = collect($blocks)->where('@type', 'BlogPosting')->values();

        expect($blogPostings->count())->toBe(1, "Expected exactly 1 BlogPosting block on /blog/{$post->slug}");

        $blogPosting = $blogPostings->first();

        expect($blogPosting['headline'] ?? null)->toBe($post->title)
            ->and($blogPosting['description'] ?? null)->toBe($post->description)
            ->and($blogPosting['datePublished'] ?? null)->toBe($post->date)
            ->and($blogPosting['author']['@id'] ?? null)->toBe(StructuredData::ORGANIZATION_ID)
            ->and($blogPosting['publisher']['@id'] ?? null)->toBe(StructuredData::ORGANIZATION_ID);
    }
});

test('every AiToolSetup guide resolves on /connect/{id}, appears in sitemap.xml, and receives non-empty reading links', function () {
    $guides = AiToolSetup::forCurrentEnvironment()->guides();
    $sitemapLocs = seoInvariantSitemapLocs();
    $blog = app(BlogContent::class);

    expect($guides)->not->toBeEmpty();

    foreach ($guides as $guide) {
        $id = $guide['id'];
        $expectedLoc = route('connect.show', ['tool' => $id]);

        expect($sitemapLocs)->toContain($expectedLoc);

        $response = $this->get('/connect/'.$id)->assertOk();
        $reading = $response->inertiaProps('reading');

        expect($reading)->toBeArray()->not->toBeEmpty();

        foreach ($reading as $item) {
            expect($item['slug'] ?? '')->toBeString()->not->toBe('')
                ->and($item['title'] ?? '')->toBeString()->not->toBe('')
                ->and($blog->find($item['slug']))->not->toBeNull();
        }
    }
});

test('llms.txt and llms-full.txt return HTTP 200 and mention all core pillars', function () {
    config(['app.url' => 'https://artfct.dev']);

    foreach (['/llms.txt', '/llms-full.txt'] as $endpoint) {
        $body = $this->get($endpoint)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->getContent();

        $lower = strtolower($body);

        foreach (['plugin', 'pstack', 'share'] as $pillar) {
            expect(str_contains($lower, $pillar))
                ->toBeTrue("Expected {$endpoint} to mention core pillar '{$pillar}'");
        }

        expect(preg_match('~https://artfct\.dev/docs(?:#|\b|/)~', $body))
            ->toBe(1, "Expected {$endpoint} to reference /docs")
            ->and(preg_match('~https://artfct\.dev/connect(?:\b|/)~', $body))
            ->toBe(1, "Expected {$endpoint} to reference /connect");
    }
});

test('retired redirect routes return HTTP 301 and are excluded from sitemap.xml', function () {
    $retiredRoutes = [
        '/free' => '/',
        '/free/' => '/',
        '/artfct-pstack' => '/blog/artfct-pstack',
        '/pricing' => '/#plans',
    ];

    foreach ($retiredRoutes as $path => $expectedTarget) {
        $this->get($path)
            ->assertStatus(301)
            ->assertRedirect($expectedTarget);
    }

    $sitemapPaths = array_map(
        fn (string $loc): string => parse_url($loc, PHP_URL_PATH) ?: '/',
        seoInvariantSitemapLocs(),
    );

    foreach (['/free', '/artfct-pstack', '/pricing'] as $retiredPath) {
        expect($sitemapPaths)->not->toContain($retiredPath);
    }
});
