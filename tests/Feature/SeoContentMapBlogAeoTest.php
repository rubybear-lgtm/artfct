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

test('what-is-an-ai-artifact renders tightened metadata, management pillars, Claude and UK disambiguation, and internal links', function () {
    $response = $this->get('/blog/what-is-an-ai-artifact')->assertOk();

    $post = $response->viewData('page')['props']['post'];
    $html = renderedBlogHtml($response);

    expect($post['title'])->toBe('What is an AI artifact? Definition and examples')
        ->and($post['updated'])->toBe('2026-12-21')
        ->and($html)
        ->toContain('Claude Artifacts vs. generic AI artifacts')
        ->toContain('Is it spelled AI artifact or AI artefact')
        ->toContain('What is AI artifact management?')
        ->toContain('Versioning without broken links')
        ->toContain('Team search across AI tools')
        ->toContain('Sharing and access control across tools')
        ->toContain('AI artefact')
        ->toContain('/blog/artfct-vs-your-ai-tools-own-sharing')
        ->toContain('/blog/artfct-vs-a-shared-drive-folder');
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
