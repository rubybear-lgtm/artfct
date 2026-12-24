<?php

namespace App\Services\Indexing;

use RuntimeException;

/**
 * Embeddings from any server that speaks `POST /v1/embeddings`.
 */
final class OpenAiCompatibleEmbeddings implements EmbeddingsContract
{
    /** TEI refuses a larger batch unless it is started with a higher limit. */
    private const BATCH_SIZE = 32;

    public function __construct(private readonly OpenAiCompatibleClient $client) {}

    public function embed(array $texts): array
    {
        $vectors = [];
        foreach (array_chunk(array_values($texts), self::BATCH_SIZE) as $batch) {
            array_push($vectors, ...$this->request($batch));
        }

        return $vectors;
    }

    public function embedQuery(string $query): array
    {
        $instruction = trim((string) config('indexing.embeddings.query_instruction'));
        // The API has no field for an instruction. This is the text form that
        // Qwen3-Embedding is trained on.
        $input = $instruction === '' ? $query : "Instruct: {$instruction}\nQuery:{$query}";

        return $this->request([$input], max(1, (int) config('indexing.embed_query_timeout_seconds', 1)))[0];
    }

    /**
     * @param  list<string>  $input
     * @return list<list<float>>
     */
    private function request(array $input, int $timeout = 30): array
    {
        $body = ['input' => $input];
        if (config('indexing.embeddings.send_dimensions')) {
            $body['dimensions'] = RealEmbeddings::DIMENSIONS;
        }

        $result = $this->client->post('embeddings', $body, $timeout);
        $rows = is_array($result) ? ($result['data'] ?? null) : null;
        if (! is_array($rows) || count($rows) !== count($input)) {
            throw new RuntimeException('The embeddings endpoint returned an unexpected number of vectors.');
        }

        $vectors = [];
        foreach ($rows as $row) {
            $index = $row['index'] ?? null;
            if (! is_int($index) || ! isset($input[$index]) || isset($vectors[$index])) {
                throw new RuntimeException('The embeddings endpoint returned an invalid index.');
            }
            $vectors[$index] = $this->vector($row['embedding'] ?? null);
        }
        ksort($vectors);

        return array_values($vectors);
    }

    /**
     * @return list<float>
     */
    private function vector(mixed $vector): array
    {
        if (! is_array($vector) || count($vector) !== RealEmbeddings::DIMENSIONS) {
            throw new RuntimeException(sprintf(
                'The embeddings model must return %d dimensions. It returned %d.',
                RealEmbeddings::DIMENSIONS,
                is_array($vector) ? count($vector) : 0,
            ));
        }

        $values = [];
        foreach ($vector as $value) {
            if (! (is_float($value) || is_int($value)) || ! is_finite((float) $value)) {
                throw new RuntimeException('The embeddings endpoint returned an invalid value.');
            }
            $values[] = (float) $value;
        }

        return $values;
    }
}
