<?php

namespace App\Enums;

/** Where a page stands, derived from its current version and never stored. */
enum ReviewLabel: string
{
    case Open = 'open';
    case Approved = 'approved';
    case ChangesRequested = 'changes_requested';
    case Unreviewed = 'unreviewed';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
