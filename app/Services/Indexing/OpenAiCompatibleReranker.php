<?php

namespace App\Services\Indexing;

use RuntimeException;

/**
 * Reranking for self-hosted deployments. OpenAI has no rerank API, so there are
 * two shapes in use: TEI's own (`texts`, answered with `index` and `score`) and
 * Cohere's (`documents`, answered with `results` and `relevance_score`), which
 * LiteLLM and other gateways follow.
 */
final class OpenAiCompatibleReranker implements RerankerContract
{
    /** TEI refuses a larger batch. Each pair is scored on its own, so batches can be merged. */
    private const BATCH_SIZE = 32;

    public function __construct(private readonly OpenAiCompatibleClient $client) {}

    public function rerank(string $query, array $candidates): array
    {
        $reranked = [];
        foreach (array_chunk(array_values($candidates), self::BATCH_SIZE) as $batch) {
            foreach ($this->scores($query, $batch) as $index => $score) {
                $reranked[] = new VectorMatch($batch[$index]->chunk, $score);
            }
        }
        usort($reranked, fn (VectorMatch $a, VectorMatch $b): int => $b->similarity <=> $a->similarity);

        return $reranked;
    }

    /**
     * @param  list<VectorMatch>  $batch
     * @return array<int, float> position in the batch => relevance from 0 to 1
     */
    private function scores(string $query, array $batch): array
    {
        $texts = array_map(fn (VectorMatch $match): string => $match->chunk->text, $batch);

        if (config('indexing.reranker.driver') === 'tei') {
            $rows = $this->client->post('reranker', ['query' => $query, 'texts' => $texts, 'truncate' => true]);
            $scoreKey = 'score';
        } else {
            $result = $this->client->post('reranker', ['query' => $query, 'documents' => $texts, 'top_n' => count($texts)]);
            $rows = is_array($result) ? ($result['results'] ?? null) : null;
            $scoreKey = 'relevance_score';
        }

        if (! is_array($rows) || count($rows) !== count($batch)) {
            throw new RuntimeException('The reranker returned an unexpected number of scores.');
        }

        $scores = [];
        foreach ($rows as $row) {
            $index = $row['index'] ?? null;
            $score = $row[$scoreKey] ?? null;
            if (! is_int($index) || ! isset($batch[$index]) || isset($scores[$index])
                || ! (is_int($score) || is_float($score)) || ! is_finite((float) $score) || $score < 0 || $score > 1) {
                throw new RuntimeException('The reranker returned an invalid index, or a score outside 0 to 1.');
            }
            $scores[$index] = (float) $score;
        }

        return $scores;
    }
}
