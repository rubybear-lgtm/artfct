<?php

namespace App\Services\Indexing;

/**
 * One chunk about to be upserted, carrying the provenance metadata spec 12
 * requires on every chunk: "artifact_id, org_id, created_at, agent,
 * repo_url, commit_sha — the provenance captured back in spec 2."
 */
final readonly class VectorChunk
{
    /** Text extracted from the artifact itself. */
    public const SOURCE_PAGE = 'page';

    /** A closing note a person confirmed on a review (RUB-717). */
    public const SOURCE_CLOSING_NOTE = 'closing_note';

    /**
     * @param  array<int, float>  $vector  empty when indexed without an embedding model
     */
    public function __construct(
        public string $text,
        public array $vector,
        public string $artifactId,
        public string $orgId,
        public string $createdAt,
        public ?string $agent,
        public ?string $repoUrl,
        public ?string $commitSha,
        /** Which text this chunk came from: self::SOURCE_PAGE or self::SOURCE_CLOSING_NOTE. */
        public string $source = self::SOURCE_PAGE,
        /** The artifact version that text was written against, when known. */
        public ?int $sourceVersion = null,
    ) {}
}
