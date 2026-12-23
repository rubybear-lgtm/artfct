<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Blog\BlogContent;

/**
 * Canonical public URL list for `/sitemap.xml` and IndexNow submissions.
 * Keep both callers on this class so a new marketing page cannot appear in
 * one surface and be missing from the other.
 */
final class SitemapUrls
{
    public function __construct(private readonly BlogContent $content) {}

    /**
     * @return list<array{loc: string, priority: string, changefreq: string, lastmod?: string}>
     */
    public function entries(): array
    {
        $urls = [
            ['loc' => rtrim(url('/'), '/').'/', 'priority' => '1.0', 'changefreq' => 'weekly'],
            ['loc' => url('/docs'), 'priority' => '0.8', 'changefreq' => 'weekly'],
            ['loc' => url('/blog'), 'priority' => '0.6', 'changefreq' => 'weekly'],
            ['loc' => url('/terms'), 'priority' => '0.3', 'changefreq' => 'yearly'],
            ['loc' => url('/privacy'), 'priority' => '0.3', 'changefreq' => 'yearly'],
            ['loc' => url('/support'), 'priority' => '0.3', 'changefreq' => 'yearly'],
        ];

        foreach ($this->content->all() as $post) {
            $urls[] = [
                'loc' => route('blog.show', ['slug' => $post->slug]),
                'priority' => '0.7',
                'changefreq' => 'monthly',
                'lastmod' => $post->updated ?? $post->date,
            ];
        }

        $urls[] = ['loc' => route('connect.index'), 'priority' => '0.8', 'changefreq' => 'monthly'];

        foreach (AiToolSetup::forCurrentEnvironment()->guides() as $guide) {
            $urls[] = [
                'loc' => route('connect.show', ['tool' => $guide['id']]),
                'priority' => '0.6',
                'changefreq' => 'monthly',
            ];
        }

        return $urls;
    }

    /**
     * @return list<string>
     */
    public function locs(): array
    {
        return array_map(
            static fn (array $entry): string => $entry['loc'],
            $this->entries(),
        );
    }
}
