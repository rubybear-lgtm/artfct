<?php

declare(strict_types=1);

namespace App\Support;

final class StructuredData
{
    public const SITE_URL = 'https://artfct.dev/';

    public const APP_URL = 'https://artfct.dev';

    public const ORGANIZATION_ID = 'https://artfct.dev/#organization';

    public const WEBSITE_ID = 'https://artfct.dev/#website';

    public const APP_ID = 'https://artfct.dev/#app';

    public const HOMEPAGE_ID = 'https://artfct.dev/#homepage';

    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG;

    /**
     * External profile and repository URLs verified in this codebase:
     * - GitHub organization: `artfct-dev` (`config/services.php`, `AiToolSetup`, `README.md`)
     * - Main repository: `server.json` (`repository.url`) and `site-chrome.tsx` footer
     * - Official plugin repository: `config/services.php` (`artfct_plugin.marketplace`) / `AiToolSetup::pluginRepoUrl()`
     *
     * @var list<string>
     */
    public const ORGANIZATION_SAME_AS = [
        'https://github.com/artfct-dev',
        'https://github.com/rubybear-lgtm/artfct',
        'https://github.com/artfct-dev/artfct-plugin',
    ];

    /**
     * Build the sitewide Schema.org `@graph` payload rendered on every public Inertia page.
     *
     * @return array<string, mixed>
     */
    public static function siteGraph(?string $component, string $pageTitle, string $pageDescription, string $logoUrl): array
    {
        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                ...($component === 'landing' ? [[
                    '@type' => 'WebPage',
                    '@id' => self::HOMEPAGE_ID,
                    'url' => self::SITE_URL,
                    'name' => $pageTitle,
                    'description' => $pageDescription,
                    'isPartOf' => ['@id' => self::WEBSITE_ID],
                    'mainEntity' => ['@id' => self::APP_ID],
                ]] : []),
                [
                    '@type' => 'WebSite',
                    '@id' => self::WEBSITE_ID,
                    'url' => self::SITE_URL,
                    'name' => 'Artfct',
                    'alternateName' => 'Artfct AI artifacts',
                    'description' => LandingAnswers::DESCRIPTION,
                    'publisher' => ['@id' => self::ORGANIZATION_ID],
                ],
                [
                    '@type' => 'WebApplication',
                    '@id' => self::APP_ID,
                    'publisher' => ['@id' => self::ORGANIZATION_ID],
                    'name' => 'Artfct',
                    'alternateName' => 'Artfct AI artifacts',
                    'url' => self::APP_URL,
                    'description' => LandingAnswers::DESCRIPTION,
                    'applicationCategory' => 'BusinessApplication',
                    'operatingSystem' => 'Web',
                ],
                [
                    '@type' => 'SoftwareApplication',
                    'publisher' => ['@id' => self::ORGANIZATION_ID],
                    'name' => 'Artfct',
                    'alternateName' => 'Artfct AI artifacts',
                    'url' => self::APP_URL,
                    'description' => LandingAnswers::DESCRIPTION,
                    'applicationCategory' => 'DeveloperApplication',
                    'operatingSystem' => 'Web',
                    'offers' => [
                        '@type' => 'Offer',
                        'price' => '0',
                        'priceCurrency' => 'USD',
                    ],
                ],
                [
                    '@type' => 'Organization',
                    '@id' => self::ORGANIZATION_ID,
                    'name' => 'Artfct',
                    'url' => self::SITE_URL,
                    'logo' => $logoUrl,
                    'description' => LandingAnswers::DESCRIPTION,
                    'sameAs' => self::ORGANIZATION_SAME_AS,
                ],
            ],
        ];
    }

    /**
     * Inline organization reference for secondary schemas such as BlogPosting.
     *
     * @return array<string, string>
     */
    public static function organizationReference(): array
    {
        return [
            '@type' => 'Organization',
            '@id' => self::ORGANIZATION_ID,
            'name' => 'Artfct',
            'url' => self::SITE_URL,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function encode(array $payload): string
    {
        return json_encode($payload, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
    }
}
