<?php

namespace App\Services\Reviews;

/**
 * Who is acting on a review. `actorId` is the identity a seat is held by:
 * `conn:{id}` for an MCP connection, `user:{id}` otherwise.
 */
final readonly class ReviewActor
{
    public function __construct(
        public int $userId,
        public string $actorId,
        public ?string $clientName = null,
    ) {}
}
