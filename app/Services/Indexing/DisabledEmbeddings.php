<?php

namespace App\Services\Indexing;

/**
 * No embedding model. Chunks are stored without a vector, and search runs on
 * Postgres full text alone.
 */
final class DisabledEmbeddings implements EmbeddingsContract
{
    public function embed(array $texts): array
    {
        return array_map(fn (): array => [], $texts);
    }

    public function embedQuery(string $query): array
    {
        return [];
    }
}
