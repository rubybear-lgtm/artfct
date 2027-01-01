<?php

use App\Enums\ReviewLabel;
use App\Enums\ReviewVerdictKind;
use App\Services\Reviews\ReviewStanding;

test('a page\'s label follows its current version', function (int $version, bool $open, array $signoffs, array $verdicts, ReviewLabel $label, ?string $note) {
    $standing = ReviewStanding::derive($version, $open, $signoffs, $verdicts);

    expect($standing->label)->toBe($label)->and($standing->note)->toBe($note);
})->with([
    'nothing yet' => [1, true, [], [], ReviewLabel::Open, null],
    'agents approving is not approval' => [1, true, [], [ReviewVerdictKind::Approve, ReviewVerdictKind::Approve], ReviewLabel::Open, null],
    'closed without a person' => [1, false, [], [ReviewVerdictKind::Approve], ReviewLabel::Unreviewed, null],
    'one seat wants changes' => [1, true, [], [ReviewVerdictKind::Approve, ReviewVerdictKind::Changes], ReviewLabel::ChangesRequested, null],
    'a person approved this version' => [2, false, [1, 2], [ReviewVerdictKind::Changes], ReviewLabel::Approved, null],
    'a newer version than the approval' => [5, false, [4], [], ReviewLabel::Unreviewed, 'v4 approved, v5 not reviewed'],
    'changes asked after an approval' => [5, true, [4], [ReviewVerdictKind::Changes], ReviewLabel::ChangesRequested, 'v4 approved, v5 not reviewed'],
]);
