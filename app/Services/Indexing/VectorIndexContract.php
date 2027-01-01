<?php

namespace App\Services\Indexing;

/**
 * One Vectorize index per tenant (spec 12: "the isolation boundary is the
 * same as everywhere else, and a shared index with metadata filtering is
 * one bug away from cross-tenant leakage") — every method here is
 * `$orgId`-scoped, and an implementation must never let one org's upsert
 * become visible to another org's query.
 */
interface VectorIndexContract
{
    /**
     * @param  array<int, VectorChunk>  $chunks
     */
    public function upsertChunks(string $orgId, string $artifactId, array $chunks): void;

    /**
     * Removes every vector belonging to one artifact — DoD: "Deleting an
     * artifact removes its vectors within one processing cycle."
     */
    public function deleteArtifactVectors(string $orgId, string $artifactId): void;

    /**
     * Replaces only the chunks of one source (a closing note, say) and keeps the
     * artifact's other chunks as they are.
     *
     * @param  array<int, VectorChunk>  $chunks
     */
    public function replaceSourceChunks(string $orgId, string $artifactId, string $source, array $chunks): void;

    /**
     * Top `$limit` chunks in `$orgId`'s index by cosine similarity to
     * `$queryVector`. Never returns chunks belonging to another org — spec
     * 13 DoD: "A search by org A's token returns nothing belonging to org
     * B."
     *
     * @param  array<int, float>  $queryVector
     * @return array<int, VectorMatch>
     */
    public function query(string $orgId, array $queryVector, int $limit): array;

    /** @return array<int, VectorMatch> */
    public function queryText(string $orgId, string $query, int $limit): array;

    /**
     * Nearest passage per authorized artifact, with the limit applied after deduplication.
     *
     * `$artifactIds`: `null` searches the whole org index; `[]` matches nothing;
     * a non-empty list restricts retrieval to those ids (collection / type scopes).
     *
     * @param  array<int, float>  $queryVector
     * @param  list<string>|null  $artifactIds
     * @return list<VectorMatch>
     */
    public function queryArtifacts(string $orgId, array $queryVector, int $limit, ?array $artifactIds = null): array;

    /**
     * @param  list<string>|null  $artifactIds
     * @return list<VectorMatch>
     */
    public function queryTextArtifacts(string $orgId, string $query, int $limit, ?array $artifactIds = null): array;

    /**
     * Bounded introductory passages for already-authorized artifact candidates.
     *
     * @param  list<string>  $artifactIds
     * @return list<VectorChunk>
     */
    public function firstChunks(string $orgId, array $artifactIds, int $perArtifact): array;

    /**
     * Whether any passage is indexed for the org. Lets search skip the
     * embedding call for a workspace that has nothing to retrieve (RUB-516).
     */
    public function hasIndexedChunks(string $orgId): bool;

    /**
     * Every vector currently stored for one org — direct inspection, for
     * the isolation test (`tenant_index_contains_no_foreign_vectors`) and
     * nothing else; a real Vectorize deployment wouldn't expose a "dump
     * everything" call outside test tooling.
     *
     * @return array<int, VectorChunk>
     */
    public function allVectorsForOrg(string $orgId): array;
}
