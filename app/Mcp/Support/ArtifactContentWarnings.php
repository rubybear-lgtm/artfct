<?php

namespace App\Mcp\Support;

use App\Services\Artifacts\PublishContractValidator;
use App\Services\Dataviz\ChartPaletteValidator;

/**
 * Warnings for published content the served page will not run or load. Shared
 * by every tool that publishes, so an edit is told the same as a deploy.
 */
final class ArtifactContentWarnings
{
    /**
     * @param  array<int|string, array{path: string, bytes: string, content_type: string, ...}>  $files
     * @param  ?bool  $hasDatabase  `true` when the bundle has a declared db, `false` when known absent for the whole artifact, `null` when unknown (e.g. partial edits or version publishes omitting `db`).
     * @return list<string>
     */
    public static function for(array $files, ?bool $hasDatabase = null): array
    {
        $warnings = [];
        $joined = implode("\n", array_map(fn (array $file): string => $file['bytes'], $files));

        if (preg_match('/onclick\s*=/i', $joined) === 1) {
            $warnings[] = 'This content includes `onclick=` handlers, which do not run on the served page. Move interactivity into a separate `.js` file in `files`.';
        }

        if (preg_match('/data:image\//i', $joined) === 1) {
            $warnings[] = 'This content includes `data:image` URIs, which are blocked on the served page. Put images in `files` and reference them by relative path.';
        }

        $hasDataFile = false;
        $hasRuntimeFetch = false;

        foreach ($files as $file) {
            $lowerPath = strtolower($file['path']);
            $lowerType = strtolower($file['content_type']);

            if (str_ends_with($lowerPath, '.json') || str_ends_with($lowerPath, '.csv')) {
                $hasDataFile = true;
            }

            if (str_contains($lowerType, 'text/html') && self::htmlHasInlineScript($file['bytes'])) {
                $warnings[] = 'Inline `<script>` blocks in '.$file['path'].' do not run on the published page: CSP is `script-src \'self\'`. Put the script in its own file (for example `app.js`) and load it with `<script src="app.js"></script>`. See get_guidance topic publish.';
            }

            if (str_contains($lowerType, 'text/html')) {
                if (self::htmlHasUnsafeInlineSvg($file['bytes'], 'foreignObject')) {
                    $warnings[] = 'Inline `<svg>` in '.$file['path'].' contains `<foreignObject>`, which should be avoided in Artfct diagrams. Use standard SVG primitives (`<text>`, `<rect>`, `<path>`).';
                }
                if (self::htmlHasUnsafeInlineSvg($file['bytes'], 'script')) {
                    $warnings[] = 'Inline `<svg>` in '.$file['path'].' contains `<script>`, which is blocked by Artfct CSP.';
                }
            }

            if ((str_contains($lowerType, 'javascript') || str_ends_with($lowerPath, '.js') || str_ends_with($lowerPath, '.mjs'))
                && preg_match('/\bfetch\s*\(/', $file['bytes']) === 1) {
                $hasRuntimeFetch = true;
            }

            $warnings = [
                ...$warnings,
                ...PublishContractValidator::firstPartyReferenceWarnings($file['path'], $file['bytes']),
            ];
        }

        if ($hasRuntimeFetch && $hasDatabase === false && ! $hasDataFile) {
            $warnings[] = 'JavaScript in this bundle calls `fetch()` at runtime, but the bundle declares neither a `db` section nor sibling `.json`/`.csv` data files. Keep living data in `/__artfct/db/` or sibling `.json`/`.csv` files so agents can read and update it through the connector.';
        }

        foreach ($files as $file) {
            if (strtolower($file['path']) === 'tokens.json') {
                $warnings = [...$warnings, ...self::chartTokenWarnings($file['bytes'])];
            }
        }

        return array_values(array_unique($warnings));
    }

    private static function htmlHasUnsafeInlineSvg(string $html, string $tag): bool
    {
        if (preg_match_all('/<svg\b[^>]*>.*?<\/svg>/is', $html, $matches) === 0) {
            return false;
        }

        foreach ($matches[0] as $svg) {
            if (preg_match('/<'.preg_quote($tag, '/').'\b/i', $svg) === 1) {
                return true;
            }
        }

        return false;
    }

    private const MAX_CHART_TOKEN_WARNINGS = 10;

    /**
     * Non-blocking validation for optional `--chart-*` tokens inside a
     * design system's `tokens.json`. Existing `tokens.json` files without
     * `--chart-*` entries pass with zero warnings.
     *
     * @return list<string>
     */
    private static function chartTokenWarnings(string $bytes): array
    {
        $decoded = json_decode($bytes, true);
        if (! is_array($decoded)) {
            return ['`tokens.json` is not valid JSON.'];
        }

        $colors = $decoded['color'] ?? null;
        if (! is_array($colors)) {
            return [];
        }

        $warnings = [];
        $omitted = 0;
        $record = static function (string $warning) use (&$warnings, &$omitted): void {
            if (count($warnings) < self::MAX_CHART_TOKEN_WARNINGS) {
                $warnings[] = $warning;
            } else {
                $omitted++;
            }
        };

        $seen = [];
        $seriesLight = [];
        $seriesDark = [];
        $surfaceLight = null;
        $surfaceDark = null;
        $hasDarkValues = false;

        foreach ($colors as $token) {
            if (! is_array($token) || ! is_string($token['name'] ?? null) || ! str_starts_with($token['name'], '--chart-')) {
                continue;
            }
            $name = $token['name'];
            if (isset($seen[$name])) {
                $record("`tokens.json` declares duplicate chart token `{$name}`.");
            }
            $seen[$name] = true;

            $value = $token['value'] ?? null;
            if (! is_string($value) || trim($value) === '' || str_contains($value, 'var(')) {
                $record("`tokens.json` chart token `{$name}` must have a non-empty value without `var()`.");

                continue;
            }

            if (preg_match('/^--chart-(series-[1-8]|surface|grid|axis|status-(good|warning|serious|critical))$/', $name) !== 1) {
                $record("`tokens.json` chart token `{$name}` is not a recognized `--chart-*` slot (`series-1..8`, `surface`, `grid`, `axis`, `status-good|warning|serious|critical`).");
            }

            $trimmed = trim($value);
            $lightHex = null;
            $darkHex = null;
            if (preg_match('/^#[0-9a-fA-F]{6}$/', $trimmed) === 1) {
                $lightHex = $trimmed;
            } elseif (preg_match('/^light-dark\(\s*(#[0-9a-fA-F]{6})\s*,\s*(#[0-9a-fA-F]{6})\s*\)$/', $trimmed, $m) === 1) {
                $lightHex = $m[1];
                $darkHex = $m[2];
                $hasDarkValues = true;
            } else {
                $record("`tokens.json` chart token `{$name}` should be a 6-digit hex color or `light-dark(#light, #dark)`.");

                continue;
            }

            if ($name === '--chart-surface') {
                $surfaceLight = $lightHex;
                $surfaceDark = $darkHex;
            } elseif (preg_match('/^--chart-series-([1-8])$/', $name, $sm) === 1) {
                $slot = (int) $sm[1];
                $seriesLight[$slot] = $lightHex;
                $seriesDark[$slot] = $darkHex ?? $lightHex;
            }
        }

        if ($seriesLight !== []) {
            ksort($seriesLight);
            $slots = array_keys($seriesLight);
            foreach (self::formatPaletteViolations('light', ChartPaletteValidator::validate(array_values($seriesLight), 'light', $surfaceLight), $slots) as $warning) {
                $record($warning);
            }
        }

        if ($hasDarkValues && $seriesDark !== []) {
            ksort($seriesDark);
            $slots = array_keys($seriesDark);
            foreach (self::formatPaletteViolations('dark', ChartPaletteValidator::validate(array_values($seriesDark), 'dark', $surfaceDark), $slots) as $warning) {
                $record($warning);
            }
        }

        if ($omitted > 0) {
            $warnings[] = "Additional `tokens.json` `--chart-*` warnings omitted ({$omitted} more).";
        }

        return $warnings;
    }

    /**
     * @param  array{ok: bool, violations: list<array<string, mixed>>}  $result
     * @param  list<int>  $slots
     * @return list<string>
     */
    private static function formatPaletteViolations(string $mode, array $result, array $slots): array
    {
        if ($result['ok']) {
            return [];
        }

        $warnings = [];
        foreach ($result['violations'] as $v) {
            $code = is_string($v['code'] ?? null) ? $v['code'] : 'palette_violation';
            if (isset($v['pair']) && is_array($v['pair']) && count($v['pair']) === 2) {
                $a = $slots[(int) $v['pair'][0]] ?? ((int) $v['pair'][0] + 1);
                $b = $slots[(int) $v['pair'][1]] ?? ((int) $v['pair'][1] + 1);
                $warnings[] = "`tokens.json` ({$mode} mode) `--chart-series-{$a}` and `--chart-series-{$b}` failed `{$code}`. See get_guidance topic dataviz.";
            } elseif (isset($v['index'])) {
                $slot = $slots[(int) $v['index']] ?? ((int) $v['index'] + 1);
                $warnings[] = "`tokens.json` ({$mode} mode) `--chart-series-{$slot}` failed `{$code}`. See get_guidance topic dataviz.";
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
