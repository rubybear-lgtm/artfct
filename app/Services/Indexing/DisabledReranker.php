<?php

namespace App\Services\Indexing;

/**
 * No reranking model: keeps the order that retrieval gave the candidates.
 *
 * The rank fusion score only says where a candidate came in each list, so it is
 * scaled to 0..1 for display and cannot say that a candidate is irrelevant.
 */
final class DisabledReranker implements RerankerContract
{
    /** The fusion score of a candidate that is first in both retrieval lists. */
    private const BEST_FUSION_SCORE = 2 / 61;

    public function rerank(string $query, array $candidates): array
    {
        return array_map(
            fn (VectorMatch $match): VectorMatch => new VectorMatch($match->chunk, min(1.0, $match->similarity / self::BEST_FUSION_SCORE)),
            array_values($candidates),
        );
    }
}
