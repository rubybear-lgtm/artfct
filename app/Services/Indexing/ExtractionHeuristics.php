<?php

namespace App\Services\Indexing;

/**
 * Pure, `Env`-free heuristics — no rendering, no I/O — so the "skip the
 * render pass when it isn't needed" decision (spec 12 DoD: "A static HTML
 * artifact indexes without a render pass where the text is already
 * present") is unit-testable on its own.
 */
final class ExtractionHeuristics
{
    /** Below this many visible characters, raw HTML is treated as an empty shell. */
    private const MIN_VISIBLE_TEXT_LENGTH = 40;

    /** Placeholders that carry table structure through whitespace collapsing. */
    private const ROW_BREAK = "\x1E";

    private const CELL_BREAK = "\x1F";

    /**
     * Whether `$html`'s raw source has enough visible text to skip a
     * render pass. A hydration shell (`<div id="root"></div>` plus a
     * script tag) strips down to almost nothing; real static content
     * doesn't. Raw markdown is never a hydration shell.
     */
    public static function needsRender(string $html): bool
    {
        if (self::looksLikeMarkdown($html)) {
            return false;
        }

        return mb_strlen(self::visibleText($html)) < self::MIN_VISIBLE_TEXT_LENGTH;
    }

    /**
     * Pure extraction of one entrypoint's text without rendering. Null when
     * the html needs a render pass, so request-path callers (read_artifact
     * serving the current version, RUB-591) fall back to the indexed text
     * instead of driving a headless browser inline — rendering stays on the
     * queue per spec 12.
     *
     * @return array{text: string, title: ?string, headings: list<string>}|null
     */
    public static function extractWithoutRender(string $html): ?array
    {
        if (self::needsRender($html)) {
            return null;
        }

        if (self::looksLikeMarkdown($html)) {
            $text = self::plainTextFromMarkdown($html);
            $title = self::titleFromMarkdown($html);
            $headings = self::headingsFromMarkdown($html);
        } else {
            $text = self::appendSearchMeta(self::visibleText($html), $html);
            $title = self::titleFromHtml($html);
            $headings = self::headingsFromHtml($html);
        }

        return ['text' => self::withoutLeadingTitle($text, $title), 'title' => $title, 'headings' => $headings];
    }

    /**
     * Strips `<script>`/`<style>` blocks, then every remaining tag,
     * collapsing whitespace — the same "visible text" extraction spec 12
     * describes for the post-render path, reused here to judge the raw
     * source before deciding whether to render at all. Each table row is
     * its own line, with cells separated by `|`, so a table stays readable.
     */
    public static function visibleText(string $html): string
    {
        $stripped = str_replace([self::ROW_BREAK, self::CELL_BREAK], ' ', self::withoutNonVisible($html));
        $marked = preg_replace(
            ['#</?(?:table|tr|caption)(?![\w-])[^>]*+>#i', '#<t[dh](?![\w-])[^>]*+>#i'],
            [self::ROW_BREAK, self::CELL_BREAK],
            $stripped,
        ) ?? $stripped;
        $withoutTags = preg_replace('#<[^>]+>#', ' ', $marked) ?? $marked;

        $lines = [];
        foreach (explode(self::ROW_BREAK, $withoutTags) as $row) {
            // Entities are decoded only after splitting, so `&#31;` in the
            // page cannot pose as a cell or row break.
            $cells = array_map(function (string $cell): string {
                $decoded = html_entity_decode($cell, ENT_QUOTES | ENT_HTML5);

                return trim(preg_replace('/\s+/', ' ', $decoded) ?? $decoded);
            }, explode(self::CELL_BREAK, $row));
            // What precedes the first cell tag of a row is not a cell.
            if (count($cells) > 1 && $cells[0] === '') {
                array_shift($cells);
            }
            if (implode('', $cells) !== '') {
                $lines[] = trim(implode(' | ', $cells));
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Appends `<meta name="artfct:search">` text after extraction (and after
     * `needsRender` has already been decided on real body text) so hydration
     * shells still render and rendered pages retain search metadata.
     */
    public static function appendSearchMeta(string $text, string $html): string
    {
        $searchMeta = self::metaContent($html, 'artfct:search');
        if ($searchMeta === null || str_contains($text, $searchMeta)) {
            return $text;
        }

        return trim($text === '' ? $searchMeta : $text."\n".$searchMeta);
    }

    /**
     * Extracts the `content` attribute of a `<meta name="$name" content="...">`
     * tag regardless of attribute order. Strips comments/script/style first,
     * skips Markdown documents, and parses attributes quote-aware so values
     * containing `>` (such as `4% -> 2%`) are preserved.
     */
    public static function metaContent(string $html, string $name): ?string
    {
        if (self::looksLikeMarkdown($html)) {
            return null;
        }

        $clean = self::withoutNonVisible($html);
        if (preg_match_all('/<meta\b((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>/i', $clean, $matches) === 0) {
            return null;
        }

        $target = strtolower($name);
        foreach ($matches[1] as $attrs) {
            if (preg_match('/\bname\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $attrs, $nameMatch) !== 1) {
                continue;
            }
            $foundName = strtolower(trim($nameMatch[1] ?: ($nameMatch[2] ?: ($nameMatch[3] ?? ''))));
            if ($foundName !== $target) {
                continue;
            }
            if (preg_match('/\bcontent\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $attrs, $contentMatch) !== 1) {
                continue;
            }
            $raw = $contentMatch[1] !== '' ? $contentMatch[1] : ($contentMatch[2] ?? '');
            if (! mb_check_encoding($raw, 'UTF-8')) {
                continue;
            }
            $decoded = trim(preg_replace('/\s+/', ' ', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5)) ?? $raw);
            if ($decoded !== '' && mb_check_encoding($decoded, 'UTF-8')) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * HTML comments are never visible text. The starter templates open with
     * a multi-line comment naming slot tags (`<header>`, `<h1>`), whose `>`
     * characters break tag-stripping and leak comment prose into the
     * indexed text (RUB-590).
     *
     * Comments, `<script>` and `<style>` blocks are stripped in one
     * leftmost-match pass: stripping comments first lets a `<!--` inside
     * inline JS pair with a later real `-->`, deleting the visible content
     * between them. Browsers also close comments at `<!-->`, `<!--->` and
     * `--!>`, so those closers are handled here too.
     *
     * Every branch is linear: unterminated comments and script/style blocks
     * swallow to end-of-input possessively (`.*+`) instead of rescanning for
     * a closer that never comes.
     */
    private static function withoutNonVisible(string $html): string
    {
        return preg_replace('#<!--(?:-?>|.*?--!?>|.*+)|<(script|style)(?![\w-])[^>]*+>(?:.*?</\1\s*>|.*+)#is', ' ', $html) ?? $html;
    }

    /**
     * True when `$content` looks like markdown rather than HTML: headings or
     * pipe tables, and no HTML document/structure tags. Used to index markdown
     * without `#` / `|---|` markup and to refuse markdown passed as `html`.
     */
    public static function looksLikeMarkdown(string $content): bool
    {
        $trimmed = ltrim($content);
        if ($trimmed === '') {
            return false;
        }

        if (preg_match('/<(?:!doctype|html|head|body|div|p|h[1-6]|table|section|article|span|a|ul|ol|li|img|script|style)\b/i', $trimmed) === 1) {
            return false;
        }

        if (preg_match('/^#{1,6}\s+\S/m', $trimmed) === 1) {
            return true;
        }

        return preg_match('/^\|.+\|[ \t]*$/m', $trimmed) === 1
            && preg_match('/^\|?[\s:|-]*-{3,}[\s:|-]*\|?\s*$/m', $trimmed) === 1;
    }

    /**
     * Plain text from markdown without heading markers or table rules. Table
     * rows keep their own line, as in `visibleText`.
     */
    public static function plainTextFromMarkdown(string $markdown): string
    {
        $lines = preg_split('/\R/', $markdown) ?: [];
        $out = [];
        $previousWasRow = false;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (preg_match('/^\|?[\s:|-]*-{3,}[\s:|-]*\|?\s*$/', $trimmed) === 1) {
                continue;
            }
            $isRow = str_starts_with($trimmed, '|');
            if ($isRow) {
                $cells = array_map('trim', explode('|', trim($trimmed, '|')));
                if (implode('', $cells) === '') {
                    continue;
                }
                $text = trim(implode(' | ', $cells));
            } elseif (preg_match('/^#{1,6}\s+(.*)$/', $trimmed, $heading) === 1) {
                $text = trim($heading[1]);
            } else {
                $text = preg_replace('/\*{1,2}|_{1,2}|`+/', '', $trimmed) ?? $trimmed;
            }
            if ($out !== []) {
                $out[] = $isRow || $previousWasRow ? "\n" : ' ';
            }
            $out[] = preg_replace('/\s+/', ' ', $text) ?? $text;
            $previousWasRow = $isRow;
        }

        return trim(implode('', $out));
    }

    /** @return list<string> */
    public static function headingsFromHtml(string $html): array
    {
        return self::headingsFromStrippedHtml(self::withoutNonVisible($html));
    }

    /** @return list<string> */
    private static function headingsFromStrippedHtml(string $html): array
    {
        if (preg_match_all('/<h([12])\b[^>]*>(.*?)<\/h\1>/is', $html, $matches) === 0) {
            return [];
        }

        $headings = [];
        foreach ($matches[2] as $inner) {
            $text = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5));
            if ($text !== '') {
                $headings[] = $text;
            }
        }

        return $headings;
    }

    /** @return list<string> `#` and `##` headings only. */
    public static function headingsFromMarkdown(string $markdown): array
    {
        $headings = [];
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (preg_match('/^#{1,2}\s+(.+)$/', trim($line), $match) === 1) {
                $text = trim($match[1]);
                if ($text !== '') {
                    $headings[] = $text;
                }
            }
        }

        return $headings;
    }

    public static function titleFromHtml(string $html): ?string
    {
        $html = self::withoutNonVisible($html);
        if (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $html, $match) === 1) {
            $title = trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5));
            if ($title !== '') {
                return $title;
            }
        }

        $headings = self::headingsFromStrippedHtml($html);

        return $headings[0] ?? null;
    }

    public static function titleFromMarkdown(string $markdown): ?string
    {
        $headings = self::headingsFromMarkdown($markdown);

        return $headings[0] ?? null;
    }

    /**
     * Drop a leading title that would otherwise duplicate the separate title
     * field returned by read_artifact.
     */
    public static function withoutLeadingTitle(string $text, ?string $title): string
    {
        if ($title === null || $title === '') {
            return $text;
        }

        $trimmed = ltrim($text);
        if (str_starts_with($trimmed, $title)) {
            $rest = trim(mb_substr($trimmed, mb_strlen($title)));

            // A title followed by a cell separator is a table's first cell.
            return str_starts_with($rest, '|') ? $text : $rest;
        }

        return $text;
    }
}
