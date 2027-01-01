<?php

namespace App\Services\Reviews;

/**
 * Who is acting on a review. `actorId` is the identity a seat is held by:
 * `conn:{id}` for an MCP connection, `user:{id}` otherwise.
 *
 * `signedInBrowser` is true only for a request the web app took from a signed-in
 * session with CSRF. Only sign-off requires it.
 */
final readonly class ReviewActor
{
    public function __construct(
        public int $userId,
        public string $actorId,
        public ?string $clientName = null,
        public bool $signedInBrowser = false,
    ) {}
}
