<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serves robots.txt from the app so the policy lives in the repository
 * instead of Cloudflare's managed block (RUB-487).
 *
 * Search and AI crawlers may read the public marketing site. Artifact, API
 * and sign-in paths are disallowed for every crawler (RUB-513) so shared
 * /a/ links and dead app shells are never crawled. Anything other than
 * production asks every crawler to stay out.
 */
class RobotsController extends Controller
{
    /**
     * Paths that serve what people published. Every crawler stays out of
     * them so shared artifacts are never crawled or indexed.
     *
     * @var list<string>
     */
    public const ARTIFACT_PATHS = ['/a/', '/p/', '/v1/'];

    public function __invoke(): Response
    {
        return response($this->body())
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    private function body(): string
    {
        if (! app()->isProduction()) {
            return "User-agent: *\nDisallow: /\n";
        }

        // Artifact, API and sign-in paths are never marketing pages. Disallow
        // them for every crawler (RUB-513) so crawlers spend budget on the
        // public site and sitemap instead of shared /a/ links and dead app shells.
        $privateDisallows = array_map(
            fn (string $path): string => "Disallow: {$path}",
            [...self::ARTIFACT_PATHS, '/login'],
        );

        $lines = [
            'User-agent: *',
            'Content-Signal: search=yes,ai-train=no,use=reference',
            'Allow: /',
            ...$privateDisallows,
            '',
            'Sitemap: '.url('/sitemap.xml'),
        ];

        return implode("\n", $lines)."\n";
    }
}
