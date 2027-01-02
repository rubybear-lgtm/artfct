<?php

namespace App\Services\Reviews;

/**
 * A word-level diff of two pages' visible text (RUB-719), for the review page's
 * "changes since" view. Myers' O(ND) algorithm, bounded twice: a page longer
 * than MAX_TOKENS words is not diffed, and a diff that needs more than
 * MAX_EDITS added or removed words gives up. Both bounds are reported as
 * `too_large`, never as a partial diff. The output is text for the page to
 * render as text, never HTML.
 */
final class PageTextDiff
{
    public const MAX_TOKENS = 4000;

    public const MAX_EDITS = 400;

    /** Words kept on each side of a change; longer unchanged runs collapse to a gap. */
    public const CONTEXT = 12;

    /**
     * @return array{status: 'unchanged'|'changed'|'too_large', segments: list<array{op: 'equal'|'added'|'removed'|'gap', text: string}>}
     */
    public static function between(string $before, string $after): array
    {
        $steps = self::script($before, $after);

        if ($steps === null) {
            return ['status' => 'too_large', 'segments' => []];
        }

        if (collect($steps)->every(fn (array $step): bool => $step['op'] === 'equal')) {
            return ['status' => 'unchanged', 'segments' => []];
        }

        return ['status' => 'changed', 'segments' => self::collapse($steps)];
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The word-by-word edit script: replaying its equal and removed steps gives
     * $before's words, and equal and added gives $after's, in order.
     *
     * @return ?list<array{op: 'equal'|'added'|'removed', text: string}> null when the page is too long or the edit distance exceeds MAX_EDITS
     */
    public static function script(string $before, string $after): ?array
    {
        $old = self::words($before);
        $new = self::words($after);

        if (count($old) > self::MAX_TOKENS || count($new) > self::MAX_TOKENS) {
            return null;
        }

        return self::myers($old, $new);
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return ?list<array{op: 'equal'|'added'|'removed', text: string}>
     */
    private static function myers(array $old, array $new): ?array
    {
        $oldCount = count($old);
        $newCount = count($new);
        $trace = [];
        $furthest = [1 => 0];

        for ($distance = 0; $distance <= min($oldCount + $newCount, self::MAX_EDITS); $distance++) {
            $trace[] = $furthest;

            for ($diagonal = -$distance; $diagonal <= $distance; $diagonal += 2) {
                $x = ($diagonal === -$distance || ($diagonal !== $distance && ($furthest[$diagonal - 1] ?? 0) < ($furthest[$diagonal + 1] ?? 0)))
                    ? ($furthest[$diagonal + 1] ?? 0)
                    : ($furthest[$diagonal - 1] ?? 0) + 1;
                $y = $x - $diagonal;

                while ($x < $oldCount && $y < $newCount && $old[$x] === $new[$y]) {
                    $x++;
                    $y++;
                }

                $furthest[$diagonal] = $x;

                if ($x >= $oldCount && $y >= $newCount) {
                    return self::backtrack($trace, $old, $new, $distance);
                }
            }
        }

        return null;
    }

    /**
     * @param  list<array<int, int>>  $trace
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{op: 'equal'|'added'|'removed', text: string}>
     */
    private static function backtrack(array $trace, array $old, array $new, int $distance): array
    {
        $x = count($old);
        $y = count($new);
        $steps = [];

        for ($step = $distance; $step >= 0; $step--) {
            $furthest = $trace[$step];
            $diagonal = $x - $y;
            $previousDiagonal = ($diagonal === -$step || ($diagonal !== $step && ($furthest[$diagonal - 1] ?? 0) < ($furthest[$diagonal + 1] ?? 0)))
                ? $diagonal + 1
                : $diagonal - 1;
            $previousX = $furthest[$previousDiagonal] ?? 0;
            $previousY = $previousX - $previousDiagonal;

            while ($x > $previousX && $y > $previousY) {
                $steps[] = ['op' => 'equal', 'text' => $old[$x - 1]];
                $x--;
                $y--;
            }

            if ($step > 0) {
                $steps[] = $x === $previousX
                    ? ['op' => 'added', 'text' => $new[$previousY]]
                    : ['op' => 'removed', 'text' => $old[$previousX]];
            }

            $x = $previousX;
            $y = $previousY;
        }

        return array_reverse($steps);
    }

    /**
     * Groups the steps into runs. An unchanged run between changes keeps CONTEXT
     * words on each side of the change and collapses the rest into one gap.
     *
     * @param  list<array{op: 'equal'|'added'|'removed', text: string}>  $steps
     * @return list<array{op: 'equal'|'added'|'removed'|'gap', text: string}>
     */
    private static function collapse(array $steps): array
    {
        $runs = [];
        foreach ($steps as $step) {
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last]['op'] === $step['op']) {
                $runs[$last]['words'][] = $step['text'];

                continue;
            }
            $runs[] = ['op' => $step['op'], 'words' => [$step['text']]];
        }

        $segments = [];
        $lastRun = count($runs) - 1;
        foreach ($runs as $index => $run) {
            $words = $run['words'];

            if ($run['op'] !== 'equal') {
                $segments[] = ['op' => $run['op'], 'text' => implode(' ', $words)];

                continue;
            }

            $head = $index > 0 ? self::CONTEXT : 0;
            $tail = $index < $lastRun ? self::CONTEXT : 0;

            if ($head + $tail >= count($words)) {
                $segments[] = ['op' => 'equal', 'text' => implode(' ', $words)];

                continue;
            }

            if ($index > 0) {
                $segments[] = ['op' => 'equal', 'text' => implode(' ', array_slice($words, 0, self::CONTEXT))];
            }
            $segments[] = ['op' => 'gap', 'text' => ''];
            if ($index < $lastRun) {
                $segments[] = ['op' => 'equal', 'text' => implode(' ', array_slice($words, -self::CONTEXT))];
            }
        }

        return $segments;
    }
}
