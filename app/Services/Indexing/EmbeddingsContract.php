<?php

namespace App\Services\Indexing;

/**
 * Text embeddings (spec 12). An implementation without a model answers with
 * empty vectors.
 */
interface EmbeddingsContract
{
    /**
     * @param  array<int, string>  $texts
     * @return array<int, array<int, float>> one vector per input text, same order
     */
    public function embed(array $texts): array;

    /** @return array<int, float> */
    public function embedQuery(string $query): array;
}
