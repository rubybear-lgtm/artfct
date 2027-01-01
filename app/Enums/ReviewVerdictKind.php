<?php

namespace App\Enums;

/** An agent seat's verdict. None of these is a sign-off. */
enum ReviewVerdictKind: string
{
    case Approve = 'approve';
    case Changes = 'changes';
    case Comment = 'comment';
}
