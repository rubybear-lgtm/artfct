<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * The design system fonts for the MCP App views. Hosts apply a resource domain
 * to scripts as well as fonts, so the views load fonts from this app only. The
 * files are the ones the Vite build already self-hosts.
 */
final class McpFonts
{
    public const FILE_PATTERN = '/\A(manrope|newsreader)-[A-Za-z0-9_-]+\.woff2?\z/';

    public static function directory(): string
    {
        return public_path('build/assets');
    }

    /** The `@font-face` rules, or an empty string when there is no build. */
    public static function css(): string
    {
        $manifest = public_path('build/fonts-manifest.json');

        if (! File::isFile($manifest)) {
            return '';
        }

        $families = File::json($manifest)['style']['familyStyles'] ?? [];
        $css = implode("\n", array_filter([$families['manrope'] ?? null, $families['newsreader'] ?? null]));
        preg_match_all('/@font-face\s*{[^}]*}/', $css, $rules);
        $css = implode("\n", $rules[0]);

        return str_replace('/build/assets/', rtrim((string) config('app.url'), '/').'/mcp-fonts/', $css);
    }
}
