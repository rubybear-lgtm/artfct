<?php

namespace App\Enums;

/** How a reviewing agent says it will watch the review. Its own word. */
enum ReviewMonitoring: string
{
    case NoneReported = 'none_reported';
    case Background = 'background';
    case Scheduled = 'scheduled';
    case Cannot = 'cannot';
}
