<?php

use App\Services\Reviews\PageTextDiff;

/*
 * RUB-719: the word diff behind "changes since vN". Replaying the script must
 * give back both inputs, and each bound must refuse rather than truncate.
 */

/** Words of $text as the diff sees them. */
function pdWords(string $text): array
{
    return preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

test('added and removed words are reported between two versions of the text', function () {
    $diff = PageTextDiff::between('Revenue grew 12% in Q3.', 'Revenue grew 18% in Q3 and Q4.');

    expect($diff['status'])->toBe('changed');
    expect(collect($diff['segments'])->where('op', 'removed')->pluck('text')->all())->toBe(['12%', 'Q3.']);
    expect(collect($diff['segments'])->where('op', 'added')->pluck('text')->all())->toBe(['18%', 'Q3 and Q4.']);
});

test('identical text is unchanged', function () {
    expect(PageTextDiff::between('Same page text.', 'Same   page text.'))->toBe(['status' => 'unchanged', 'segments' => []]);
});

test('replaying the script gives back both texts, for random word sequences', function () {
    mt_srand(719);
    $alphabet = ['a', 'b', 'c', 'dd', 'e'];

    for ($case = 0; $case < 200; $case++) {
        $before = collect(range(1, mt_rand(0, 25)))->map(fn () => $alphabet[mt_rand(0, 4)])->implode(' ');
        $after = collect(range(1, mt_rand(0, 25)))->map(fn () => $alphabet[mt_rand(0, 4)])->implode(' ');

        $script = PageTextDiff::script($before, $after);

        expect($script)->not->toBeNull()
            ->and(collect($script)->whereIn('op', ['equal', 'removed'])->pluck('text')->values()->all())->toBe(pdWords($before))
            ->and(collect($script)->whereIn('op', ['equal', 'added'])->pluck('text')->values()->all())->toBe(pdWords($after));
    }
});

test('a long unchanged run between two edits collapses to its context', function () {
    $filler = implode(' ', array_map(fn (int $n) => "word{$n}", range(1, 200)));
    $diff = PageTextDiff::between("intro old {$filler} outro", "intro new {$filler} outro");

    $gaps = collect($diff['segments'])->where('op', 'gap');

    expect($diff['status'])->toBe('changed')
        ->and($gaps)->toHaveCount(1)
        ->and(collect($diff['segments'])->where('op', 'equal')->sum(fn (array $segment) => count(pdWords($segment['text']))))
        ->toBeLessThanOrEqual(4 * PageTextDiff::CONTEXT);
});

test('a page over the word bound is too large even when only one word changed', function () {
    $long = implode(' ', array_fill(0, PageTextDiff::MAX_TOKENS + 1, 'word'));

    expect(PageTextDiff::between($long.' end', $long.' fin'))->toBe(['status' => 'too_large', 'segments' => []])
        ->and(PageTextDiff::script($long.' end', $long.' fin'))->toBeNull();
});

test('an edit larger than the edit bound is too large, not partly diffed', function () {
    $half = (int) (PageTextDiff::MAX_EDITS / 2) + 50;
    $before = implode(' ', array_map(fn (int $n) => "old{$n}", range(1, $half)));
    $after = implode(' ', array_map(fn (int $n) => "new{$n}", range(1, $half)));

    expect(PageTextDiff::between($before, $after))->toBe(['status' => 'too_large', 'segments' => []]);
});
