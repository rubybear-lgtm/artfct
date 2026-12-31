<?php

declare(strict_types=1);

use App\Services\Blog\BlogContent;

/**
 * Editorial blog-to-blog internal links added for `rec-05` and the 15 missing
 * link items (`ml-01` through `ml-25`) in the Living SEO & AEO Content Map.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function seoContentMapBlogLinks(): array
{
    return [
        'ml-01' => ['artfct-vs-your-ai-tools-own-sharing', 'why-your-ai-tools-cannot-see-each-others-work'],
        'ml-18' => ['artfct-vs-your-ai-tools-own-sharing', 'what-is-an-ai-artifact'],
        'ml-02' => ['why-your-ai-tools-cannot-see-each-others-work', 'artfct-vs-your-ai-tools-own-sharing'],
        'ml-15' => ['why-your-ai-tools-cannot-see-each-others-work', 'artfct-vs-a-shared-drive-folder'],
        'ml-03' => ['who-sees-what-your-ai-makes', 'artfct-vs-your-ai-tools-own-sharing'],
        'ml-11' => ['who-sees-what-your-ai-makes', 'why-your-ai-tools-cannot-see-each-others-work'],
        'ml-25' => ['who-sees-what-your-ai-makes', 'artfct-vs-a-shared-drive-folder'],
        'ai-mgmt-from-access' => ['who-sees-what-your-ai-makes', 'ai-artifact-management'],
        'ai-mgmt-from-definition' => ['what-is-an-ai-artifact', 'ai-artifact-management'],
        'ai-mgmt-from-share-claude' => ['share-claude-code-codex-output-with-team', 'ai-artifact-management'],
        'ml-10' => ['finding-what-your-ai-already-made', 'artfct-vs-your-ai-tools-own-sharing'],
        'ml-12' => ['finding-what-your-ai-already-made', 'why-your-ai-tools-cannot-see-each-others-work'],
        'ml-16' => ['finding-what-your-ai-already-made', 'artfct-vs-a-shared-drive-folder'],
        'rec-05-stop-contradicting' => ['finding-what-your-ai-already-made', 'stop-ai-tools-contradicting-each-other'],
        'ml-13' => ['one-link-that-keeps-its-history', 'artfct-vs-your-ai-tools-own-sharing'],
        'ml-17' => ['one-link-that-keeps-its-history', 'why-your-ai-tools-cannot-see-each-others-work'],
        'ml-14' => ['artfct-vs-a-shared-drive-folder', 'why-your-ai-tools-cannot-see-each-others-work'],
        'ml-22' => ['artfct-plugin-v1-5', 'stop-ai-tools-contradicting-each-other'],
        'ml-24' => ['stop-ai-tools-contradicting-each-other', 'artfct-plugin-v1-5'],
    ];
}

test('each mapped editorial blog-to-blog link renders in the source article body and main content', function (string $sourceSlug, string $targetSlug) {
    $response = $this->get('/blog/'.$sourceSlug);

    $response->assertOk();

    $expectedHref = url('/blog/'.$targetSlug);
    $props = $response->viewData('page')['props'];
    $bodyHtml = collect($props['post']['blocks'])
        ->where('type', 'html')
        ->pluck('html')
        ->implode("\n");

    expect($response->getContent())->toContain(trim(json_encode('/blog/'.$targetSlug, JSON_THROW_ON_ERROR), '"'))
        ->and($bodyHtml)->toMatch('/<a\s[^>]*href="'.preg_quote($expectedHref, '/').'"[^>]*>[^<]+<\/a>/');

    $post = app(BlogContent::class)->find($sourceSlug);
    expect($post)->not->toBeNull();

    $standalone = app(BlogContent::class)->standalone($post);
    preg_match('#<main\b[^>]*>(.*?)</main>#s', $standalone, $main);

    expect($main[1] ?? '')
        ->toMatch('/<a\s[^>]*href="https:\/\/artfct\.dev\/blog\/'.preg_quote($targetSlug, '/').'"[^>]*>[^<]+<\/a>/');
})->with(fn (): array => seoContentMapBlogLinks());

test('every linked target blog post resolves with HTTP 200', function (string $targetSlug) {
    $this->get('/blog/'.$targetSlug)->assertOk();
})->with(fn (): array => collect(seoContentMapBlogLinks())
    ->pluck(1)
    ->unique()
    ->mapWithKeys(fn (string $slug): array => [$slug => [$slug]])
    ->all());
