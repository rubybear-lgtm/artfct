<?php

namespace App\Mcp\Support;

/**
 * Warnings for published content the served page will not run or load. Shared
 * by every tool that publishes, so an edit is told the same as a deploy.
 */
final class ArtifactContentWarnings
{
    /**
     * @param  array<int|string, array{path: string, bytes: string, content_type: string, ...}>  $files
     * @return list<string>
     */
    public static function for(array $files): array
    {
        $warnings = [];
        $joined = implode("\n", array_map(fn (array $file): string => $file['bytes'], $files));

        if (preg_match('/onclick\s*=/i', $joined) === 1) {
            $warnings[] = 'This content includes `onclick=` handlers, which do not run on the served page. Move interactivity into a separate `.js` file in `files`.';
        }

        if (preg_match('/data:image\//i', $joined) === 1) {
            $warnings[] = 'This content includes `data:image` URIs, which are blocked on the served page. Put images in `files` and reference them by relative path.';
        }

        foreach ($files as $file) {
            if (str_contains(strtolower($file['content_type']), 'text/html') && self::htmlHasInlineScript($file['bytes'])) {
                $warnings[] = 'Inline `<script>` blocks in '.$file['path'].' do not run on the published page: CSP is `script-src \'self\'`. Put the script in its own file (for example `app.js`) and load it with `<script src="app.js"></script>`. See get_guidance topic publish.';

                break;
            }
        }

        return $warnings;
    }

    /** True when the HTML has a `<script>` element without a `src` attribute. */
    private static function htmlHasInlineScript(string $html): bool
    {
        if (preg_match_all('/<script\b([^>]*)>/i', $html, $matches) === 0) {
            return false;
        }

        foreach ($matches[1] as $attributes) {
            if (preg_match('/(?:^|\s)src\s*=\s*(?:"[^"]+"|\'[^\']+\'|[^\s>"\']+)/i', $attributes) !== 1) {
                return true;
            }
        }

        return false;
    }
}
