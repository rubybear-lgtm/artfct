<?php

namespace Tests\Feature;

use App\Services\Blog\BlogContent;
use App\Services\Blog\BlogRenderer;
use Tests\TestCase;

class BlogPermalinksTest extends TestCase
{
    public function test_it_renders_the_blog_index_with_post_metadata(): void
    {
        $this->get(route('blog'))
            ->assertOk()
            ->assertSee('stop-ai-tools-contradicting-each-other');
    }

    public function test_it_renders_a_permalink_for_the_blog_post(): void
    {
        $this->get(route('blog.show', ['slug' => 'stop-ai-tools-contradicting-each-other']))
            ->assertOk()
            ->assertSee('stop-ai-tools-contradicting-each-other');
    }

    public function test_it_returns_404_for_unknown_blog_permalinks_and_redirects_removed_ones(): void
    {
        $this->get('/blog/not-a-real-post')->assertNotFound();
        $this->get('/blog/mermaid-diagrams')->assertRedirect('/blog')->assertStatus(301);
    }

    public function test_it_includes_the_blog_permalink_in_the_sitemap(): void
    {
        $response = $this->get(route('sitemap'));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/xml; charset=UTF-8');
        $response->assertSee(
            route('blog.show', ['slug' => 'stop-ai-tools-contradicting-each-other']),
            escape: false,
        );
    }

    public function test_the_blog_post_declares_article_metadata_and_blogposting_structured_data(): void
    {
        $response = $this->get(route('blog.show', ['slug' => 'stop-ai-tools-contradicting-each-other']));

        $response->assertOk();
        $response->assertSee('<meta property="og:type" content="article" />', escape: false);
        $response->assertSee('"@context":"https://schema.org"', escape: false);
        $response->assertSee('"@type":"BlogPosting"', escape: false);
        $response->assertSee('"datePublished":"2026-10-05"', escape: false);
    }

    public function test_the_blog_index_stays_a_website_without_blogposting_data(): void
    {
        $response = $this->get(route('blog'));

        $response->assertOk();
        $response->assertSee('<meta property="og:type" content="website" />', escape: false);
        $response->assertDontSee('BlogPosting', escape: false);
    }

    public function test_companion_pstack_posts_are_published_and_cross_linked(): void
    {
        $this->get('/blog/pstack-without-cursor')
            ->assertOk()
            ->assertSee('Using pstack without Cursor: Claude Code and ports')
            ->assertSee('"@type":"FAQPage"', escape: false);

        $this->get('/blog/where-pstack-artifacts-live')
            ->assertOk()
            ->assertSee('pstack verification skills: where the proof lives')
            ->assertSee('"@type":"FAQPage"', escape: false);

        $response = $this->get('/blog/artfct-pstack');
        $response->assertOk();

        $props = $response->viewData('page')['props'];
        $relatedSlugs = array_column($props['relatedPosts'], 'slug');

        $this->assertNotContains('artfct-pstack', $relatedSlugs);
        $this->assertContains('pstack-without-cursor', $relatedSlugs);
        $this->assertContains('where-pstack-artifacts-live', $relatedSlugs);

        $bodyHtml = collect($props['post']['blocks'])
            ->where('type', 'html')
            ->pluck('html')
            ->implode("\n");

        $this->assertStringContainsString('/blog/pstack-without-cursor', $bodyHtml);
        $this->assertStringContainsString('/blog/where-pstack-artifacts-live', $bodyHtml);
    }

    public function test_blog_post_without_faq_section_omits_faqpage_schema(): void
    {
        $directory = sys_get_temp_dir().'/artfct-blog-nofaq-'.bin2hex(random_bytes(6));
        mkdir($directory);

        try {
            file_put_contents($directory.'/no-faq.md', <<<'MD'
---
slug: no-faq
title: Post without an FAQ section
description: A short description for a temporary post without any FAQ headings.
date: 2030-01-02
tag: workflows
published: true
surface: explainer
register: glean-formal
target: no faq
---

A lead paragraph for the temporary post.

## Only one section

No questions heading here.
MD);

            app()->instance(
                BlogContent::class,
                new BlogContent(new BlogRenderer, $directory),
            );

            $response = $this->get('/blog/no-faq');

            $response->assertOk();
            $response->assertSee('"@type":"BlogPosting"', escape: false);
            $response->assertSee('"@type":"BreadcrumbList"', escape: false);
            $response->assertDontSee('"@type":"FAQPage"', escape: false);
        } finally {
            @unlink($directory.'/no-faq.md');
            @rmdir($directory);
        }
    }

    public function test_faq_schema_strips_inline_markdown_from_questions_and_answers(): void
    {
        $directory = sys_get_temp_dir().'/artfct-blog-faqmd-'.bin2hex(random_bytes(6));
        mkdir($directory);

        try {
            file_put_contents($directory.'/faq-md.md', <<<'MD'
---
slug: faq-md
title: Post with formatted FAQ
description: A temporary post whose FAQ heading includes inline markdown.
date: 2030-01-03
tag: workflows
published: true
surface: explainer
register: glean-formal
target: formatted faq
---

A lead paragraph for the temporary post.

## Questions

### Does `artfct-pstack` work with **Codex**?

Yes. Run `publish-evidence` after [connecting Codex](https://artfct.dev/connect/connect-codex).
MD);

            app()->instance(
                BlogContent::class,
                new BlogContent(new BlogRenderer, $directory),
            );

            $html = $this->get('/blog/faq-md')->assertOk()->getContent();
            preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);
            $schemas = collect($matches[1])
                ->map(fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR))
                ->keyBy(fn (array $item): string => $item['@type'] ?? 'graph');

            $this->assertTrue($schemas->has('FAQPage'));
            $entry = $schemas['FAQPage']['mainEntity'][0];
            $this->assertSame('Does artfct-pstack work with Codex?', $entry['name']);
            $this->assertSame('Yes. Run publish-evidence after connecting Codex.', $entry['acceptedAnswer']['text']);
        } finally {
            @unlink($directory.'/faq-md.md');
            @rmdir($directory);
        }
    }
}
