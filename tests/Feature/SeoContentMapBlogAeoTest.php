<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withoutVite();
});

function renderedBlogHtml(TestResponse $response): string
{
    $blocks = $response->viewData('page')['props']['post']['blocks'] ?? [];

    return collect($blocks)
        ->where('type', 'html')
        ->pluck('html')
        ->implode("\n");
}

function renderedBlogFaqQuestions(TestResponse $response): array
{
    $faqs = $response->viewData('page')['props']['faqs'] ?? [];

    return array_column($faqs, 'question');
}

test('artfct-pstack clarifies Artfct adaptation vs pstack and links built-in sharing comparison', function () {
    $response = $this->get('/blog/artfct-pstack')->assertOk();

    $html = renderedBlogHtml($response);
    $faqQuestions = renderedBlogFaqQuestions($response);

    expect($html)
        ->toContain('What is the difference between artfct-pstack and pstack?')
        ->toContain('adaptation and integration')
        ->toContain('generic community port')
        ->toContain('/blog/artfct-vs-your-ai-tools-own-sharing')
        ->and($faqQuestions)->toContain('Is artfct-pstack a community port of pstack?');
});

test('what-is-an-ai-artifact renders tightened metadata, Claude and UK disambiguation, and links the management guide', function () {
    $response = $this->get('/blog/what-is-an-ai-artifact')->assertOk();

    $post = $response->viewData('page')['props']['post'];
    $html = renderedBlogHtml($response);

    expect($post['title'])->toBe('What is an AI artifact? Definition and examples')
        ->and($post['updated'])->toBe('2026-12-30')
        ->and($html)
        ->toContain('Claude Artifacts vs. generic AI artifacts')
        ->toContain('Is it spelled AI artifact or AI artefact')
        ->toContain('Keeping AI artifacts across tools')
        ->toContain('/blog/ai-artifact-management')
        ->not->toContain('What is AI artifact management?')
        ->not->toContain('Versioning without broken links')
        ->toContain('AI artefact')
        ->toContain('/blog/artfct-vs-your-ai-tools-own-sharing');
});

test('ai-artifact-management renders answer-first lead, outline sections, FAQ, and BlogPosting dates', function () {
    $response = $this->get('/blog/ai-artifact-management')->assertOk();

    $post = $response->viewData('page')['props']['post'];
    $html = renderedBlogHtml($response);
    $faqQuestions = renderedBlogFaqQuestions($response);

    expect($post['title'])->toBe('AI artifact management: keep, find, update AI work')
        ->and($post['date'])->toBe('2026-12-30')
        ->and($post['updated'])->toBe('2026-12-30')
        ->and($post['description'])->toContain('AI artifact management keeps finished AI outputs')
        ->and($html)
        ->toContain('Why does finished AI work get hard to manage?')
        ->toContain('How do you manage AI artifacts, step by step?')
        ->toContain('Which way of managing AI artifacts fits your team?')
        ->toContain('How does Artfct handle each step?')
        ->toContain('/blog/what-is-an-ai-artifact')
        ->toContain('/blog/who-sees-what-your-ai-makes')
        ->toContain('/blog/share-claude-code-codex-output-with-team')
        ->toContain('/blog/why-your-ai-tools-cannot-see-each-others-work')
        ->toContain('/blog/one-link-that-keeps-its-history')
        ->toContain('/blog/finding-what-your-ai-already-made')
        ->toContain('/blog/artfct-vs-a-shared-drive-folder')
        ->toContain('/connect')
        ->toContain('/docs')
        ->and($faqQuestions)->toContain('Which AI outputs should a team save?')
        ->and($faqQuestions)->toContain('How do you update an AI artifact without breaking links to it?');

    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $response->getContent(), $matches);
    $blocks = array_map(
        fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR),
        $matches[1] ?? [],
    );
    $blogPosting = collect($blocks)->firstWhere('@type', 'BlogPosting');
    $faqPage = collect($blocks)->firstWhere('@type', 'FAQPage');

    expect($blogPosting)->not->toBeNull()
        ->and($blogPosting['datePublished'] ?? null)->toBe('2026-12-30')
        ->and($blogPosting['dateModified'] ?? null)->toBe('2026-12-30')
        ->and($blogPosting['headline'] ?? null)->toBe('AI artifact management: keep, find, update AI work')
        ->and($faqPage)->not->toBeNull()
        ->and($faqPage['mainEntity'] ?? [])->not->toBeEmpty();
});

test('share-claude-code-codex-output-with-team renders tryartifacts disambiguation and required cross-links', function () {
    $response = $this->get('/blog/share-claude-code-codex-output-with-team')->assertOk();

    $post = $response->viewData('page')['props']['post'];
    $html = renderedBlogHtml($response);
    $faqQuestions = renderedBlogFaqQuestions($response);
    $pageHtml = $response->getContent();

    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $pageHtml, $matches);
    $schemas = collect($matches[1])
        ->map(fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR))
        ->keyBy(fn (array $item): string => $item['@type'] ?? 'graph');

    $blogPosting = $schemas['BlogPosting'] ?? null;
    $faqNames = collect($schemas['FAQPage']['mainEntity'] ?? [])
        ->pluck('name')
        ->all();

    expect($post['title'])->toBe('Share Claude Code or Codex output with your team')
        ->and($post['date'])->toBe('2026-12-17')
        ->and($post['updated'])->toBe('2026-12-30')
        ->and($blogPosting)->not->toBeNull()
        ->and($blogPosting['datePublished'] ?? null)->toBe('2026-12-17')
        ->and($blogPosting['dateModified'] ?? null)->toBe('2026-12-30')
        ->and($html)
        ->toContain('session link or an export')
        ->toContain('A read-only snapshot that later messages do not change')
        ->toContain('https://learn.chatgpt.com/docs/get-started-with-chatgpt')
        ->not->toContain('does not describe a share link')
        ->toContain('Artfct vs. Artifacts (tryartifacts.com)')
        ->toContain('tryartifacts.com')
        ->toContain('/blog/share-github-copilot-output-with-team')
        ->toContain('/blog/artfct-plugin-v1-5')
        ->toContain('/blog/artfct-vs-your-ai-tools-own-sharing')
        ->toContain('/blog/stop-ai-tools-contradicting-each-other')
        ->and($faqQuestions)
        ->toContain('Can I share a Codex session with a teammate?')
        ->toContain('Can two people use the same Claude Code session?')
        ->and($faqNames)
        ->toContain('Can I share a Codex session with a teammate?')
        ->toContain('Can two people use the same Claude Code session?');
});

test('share-github-copilot-output-with-team renders GitHub comparison table and required cross-links', function () {
    $response = $this->get('/blog/share-github-copilot-output-with-team')->assertOk();

    $post = $response->viewData('page')['props']['post'];
    $html = renderedBlogHtml($response);

    expect($post['title'])->toBe('Share GitHub Copilot output with your team')
        ->and($html)
        ->toContain('How does Artfct compare to PR comments, Gists, and Copilot Spaces?')
        ->toContain('<table')
        ->toContain('GitHub PR comments')
        ->toContain('GitHub Gists')
        ->toContain('GitHub Copilot Spaces')
        ->toContain('/blog/share-claude-code-codex-output-with-team')
        ->toContain('/blog/artfct-plugin-v1-5')
        ->toContain('/connect/connect-copilot');
});
