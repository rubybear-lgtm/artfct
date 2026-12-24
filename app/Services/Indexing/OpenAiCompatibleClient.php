<?php

namespace App\Services\Indexing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Posts to the embeddings or reranker endpoint an operator configured: a local
 * TEI container, or a gateway such as LiteLLM or Azure OpenAI. The configured
 * URL is the whole endpoint, because gateways differ in path and query string.
 *
 * Errors name the service and the status, never the response body, which can
 * repeat the artifact text that was sent.
 */
final class OpenAiCompatibleClient
{
    /**
     * @param  'embeddings'|'reranker'  $service
     * @param  array<string, mixed>  $body
     */
    public function post(string $service, array $body, int $timeout = 30): mixed
    {
        $url = (string) config("indexing.{$service}.url");
        if ($url === '') {
            throw new RuntimeException("The {$service} endpoint is not configured.");
        }

        $key = (string) config("indexing.{$service}.key");
        $keyHeader = (string) config("indexing.{$service}.key_header");
        $headers = match (true) {
            $key === '' => [],
            strtolower($keyHeader) === 'authorization' => ['Authorization' => "Bearer {$key}"],
            default => [$keyHeader => $key],
        };
        $model = (string) config("indexing.{$service}.model");

        try {
            $response = Http::withHeaders($headers)->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(min(5, $timeout))->timeout($timeout)
                ->post($url, [...($model === '' ? [] : ['model' => $model]), ...$body]);
        } catch (ConnectionException) {
            throw new RuntimeException("The {$service} request timed out or could not connect.");
        }

        if (! $response->successful()) {
            throw new RuntimeException("The {$service} request failed (HTTP {$response->status()}).");
        }

        return $response->json();
    }
}
