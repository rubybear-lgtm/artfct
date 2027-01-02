<?php

namespace App\Services\Reviews;

use App\Enums\ReviewLabel;
use App\Enums\ReviewVerdictKind;

/** Where a reviewed page stands at its current version. */
final readonly class ReviewStanding
{
    private function __construct(
        public ReviewLabel $label,
        public ?string $note,
        public ?int $approvedVersion,
    ) {}

    /**
     * Only a person's sign-off on the current version reads as approved.
     *
     * @param  list<int>  $signedOffVersions
     * @param  list<ReviewVerdictKind>  $currentVerdicts  verdicts of counted seats on the current version
     */
    public static function derive(int $currentVersion, bool $isOpen, array $signedOffVersions, array $currentVerdicts): self
    {
        $approvedVersion = $signedOffVersions === [] ? null : max($signedOffVersions);

        if (in_array($currentVersion, $signedOffVersions, true)) {
            return new self(ReviewLabel::Approved, null, $currentVersion);
        }

        $note = $approvedVersion === null ? null : "v{$approvedVersion} approved, v{$currentVersion} not reviewed";

        $label = match (true) {
            in_array(ReviewVerdictKind::Changes, $currentVerdicts, true) => ReviewLabel::ChangesRequested,
            $isOpen => ReviewLabel::Open,
            default => ReviewLabel::Unreviewed,
        };

        return new self($label, $note, $approvedVersion);
    }
}
