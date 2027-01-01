<?php

namespace App\Services\Reviews;

use RuntimeException;

/** A review rule refused the request. `errorCode` is stable and machine-readable. */
final class ReviewException extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
