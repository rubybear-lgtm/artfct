<?php

namespace App\Enums;

/** How a closed review ended. None reads as approved: only a person's sign-off does. */
enum ReviewOutcome: string
{
    case Proceed = 'proceed';
    case Revise = 'revise';
    case Dropped = 'dropped';
}
