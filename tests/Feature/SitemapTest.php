<?php

use App\Services\Blog\BlogContent;
use App\Services\Blog\BlogRenderer;
use Illuminate\Support\Facades\File;

test('the sitemap includes the legal pages', function () {
    $response = test()->get(route('sitemap'));

    $response->assertOk();

    $response->assertSee(url('/terms'), escape: false);
    $response->assertSee(url('/privacy'), escape: false);
    $response->assertSee(url('/support'), escape: false);
});

test('the legal pages are marked as yearly and low priority', function () {
    $content = test()->get(route('sitemap'))->getContent();

    foreach (['terms', 'privacy', 'support'] as $page) {
        expect($content)->toMatch(
            '#<loc>'.preg_quote(url('/'.$page), '#').'</loc>\s*'
                .'<changefreq>yearly</changefreq>\s*'
                .'<priority>0\.3</priority>#',
        );
    }
});

test('the sitemap homepage entry ends with a trailing slash and includes companion pstack posts', function () {
    $content = test()->get(route('sitemap'))->getContent();
    $expectedHome = rtrim(url('/'), '/').'/';

    expect($content)->toContain("<loc>{$expectedHome}</loc>")
        ->and($content)->toContain('<loc>'.route('blog.show', ['slug' => 'artfct-pstack']).'</loc>')
        ->and($content)->toContain('<loc>'.route('blog.show', ['slug' => 'pstack-without-cursor']).'</loc>')
        ->and($content)->toContain('<loc>'.route('blog.show', ['slug' => 'where-pstack-artifacts-live']).'</loc>')
        ->and($content)->toContain('<lastmod>2026-12-08</lastmod>');
});

test('every sitemap URL returns 200 with a matching canonical URL, valid JSON-LD, and no noindex', function () {
    app()->detectEnvironment(fn (): string => 'production');

    $xml = simplexml_load_string(test()->get(route('sitemap'))->getContent());
    expect($xml)->not->toBeFalse();

    $locs = [];
    foreach ($xml->url as $entry) {
        $locs[] = (string) $entry->loc;
    }

    expect($locs)->not->toBeEmpty();

    $homeLoc = rtrim(url('/'), '/').'/';

    foreach ($locs as $loc) {
        $path = parse_url($loc, PHP_URL_PATH) ?: '/';
        $response = test()->get($path);

        $response->assertOk();
        expect($response->headers->get('X-Robots-Tag', ''))->not->toContain('noindex');

        $html = $response->getContent();
        expect($html)->toContain('<link rel="canonical" href="'.$loc.'" />')
            ->and($html)->not->toContain('name="robots" content="noindex');

        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);
        $schemas = array_map(
            fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR),
            $matches[1],
        );
        $byType = collect($schemas)->keyBy(fn (array $item): string => $item['@type'] ?? 'graph');

        if ($loc === $homeLoc) {
            expect($byType->has('BreadcrumbList'))->toBeFalse();
        } else {
            expect($byType->has('BreadcrumbList'))->toBeTrue();
            $items = $byType['BreadcrumbList']['itemListElement'];
            expect(end($items)['item'])->toBe($loc);
        }
    }
});

test('a refreshed post reports its updated date as lastmod and an untouched post its publish date', function () {
    $directory = sys_get_temp_dir().'/artfct-sitemap-'.bin2hex(random_bytes(6));
    File::makeDirectory($directory);

    $draft = fn (string $slug, string $updated = ''): string => <<<MD
---
slug: {$slug}
title: A post about a temporary subject
description: A description of a temporary subject.
date: 2030-01-01
{$updated}
tag: workflows
published: true
surface: explainer
register: glean-formal
target: a temporary question
---

A lead paragraph.

## A section

Some prose.
MD;

    try {
        File::put($directory.'/refreshed.md', $draft('refreshed', 'updated: 2030-02-02'));
        File::put($directory.'/untouched.md', $draft('untouched'));
        app()->instance(BlogContent::class, new BlogContent(new BlogRenderer, $directory));

        $xml = simplexml_load_string(test()->get(route('sitemap'))->assertOk()->getContent());
        $lastmod = [];

        foreach ($xml->url as $entry) {
            $lastmod[(string) $entry->loc] = (string) $entry->lastmod;
        }

        expect($lastmod[route('blog.show', ['slug' => 'refreshed'])])->toBe('2030-02-02')
            ->and($lastmod[route('blog.show', ['slug' => 'untouched'])])->toBe('2030-01-01');
    } finally {
        File::deleteDirectory($directory);
    }
});
