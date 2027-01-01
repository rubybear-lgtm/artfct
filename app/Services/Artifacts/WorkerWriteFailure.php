<?php

namespace App\Services\Artifacts;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Carries bounded diagnostic metadata across the Worker/MCP boundary.
 * Never include headers other than CF-Ray, response bodies, tokens or files.
 */
final class WorkerWriteFailure
{
    /** @return array<string, mixed> */
    public static function details(string $referenceId, string $phase, ?Response $response = null): array
    {
        $code = $response?->json('error.code');
        $ray = $response?->header('CF-Ray');

        return array_filter([
            'reference_id' => $referenceId,
            'phase' => $phase,
            'worker_status' => $response?->status(),
            'worker_code' => is_string($code) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $code) === 1 ? $code : null,
            'worker_ray_id' => is_string($ray) && preg_match('/\A[a-fA-F0-9]{16,32}(?:-[A-Z]{3})?\z/', $ray) === 1 ? $ray : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /** @param array<string, mixed> $details */
    public static function log(array $details): void
    {
        Log::warning('Artifact Worker write failed.', $details);
    }

    public static function isContention(Response $response): bool
    {
        return $response->status() === 503
            && $response->json('error.code') === 'internal_error'
            && $response->json('error.details.retryable') === true;
    }
}
