<?php

namespace App\Services\Reviews;

/**
 * An artifact the caller was just shown to have access to, at its current
 * version. Only a boundary that checked access builds one.
 */
final readonly class ArtifactSnapshot
{
    public function __construct(
        public string $artifactId,
        public int $version,
        public ?string $title = null,
    ) {}
}
