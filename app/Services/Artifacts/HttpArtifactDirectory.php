<?php

namespace App\Services\Artifacts;

use App\Contracts\ArtifactDirectory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Http;

/**
 * Calls the Worker's org artifact endpoints (spec 08).
 * Authenticated with sessionJwt from the Laravel control plane.
 */
final class HttpArtifactDirectory implements ArtifactDirectory
{
    public function __construct(
        private readonly ?string $baseUrl = null,
    ) {}

    public static function default(): self
    {
        return new self(
            config('services.worker.base_url') ?: null,
        );
    }

    public function requireViewerCredential(string $orgSlug): void
    {
        // Nothing to gate when no Worker is configured: every read answers empty.
        if (! $this->baseUrl) {
            return;
        }

        // Discard the token — minting alone is the fail-closed gate for search
        // when vector scoring would otherwise skip every Worker list call.
        WorkerCredential::forOrg($orgSlug);
    }

    public function listArtifacts(
        string $orgSlug,
        array $filters = [],
        ?string $cursor = null,
        int $limit = 50,
    ): array {
        if (! $this->baseUrl) {
            return ['artifacts' => [], 'next_cursor' => null];
        }

        $params = ['limit' => $limit];
        if ($cursor) {
            $params['cursor'] = $cursor;
        }
        foreach ($filters as $key => $value) {
            if ($value !== null && $value !== '') {
                $params[$key] = $value;
            }
        }

        $response = Http::withToken(WorkerCredential::forOrg($orgSlug))
            ->get(rtrim($this->baseUrl, '/')."/v1/orgs/{$orgSlug}/artifacts", $params);

        // The Worker answers 422 for the whole `ids` list when any id is not a
        // permanent artifact id. Retry id by id so one malformed id is dropped
        // instead of failing the search.
        if ($response->status() === 422 && str_contains((string) ($params['ids'] ?? ''), ',')) {
            $artifacts = [];
            foreach (array_filter(explode(',', (string) $params['ids']), fn (string $id): bool => $id !== '') as $id) {
                $single = $this->listArtifacts($orgSlug, [...$filters, 'ids' => $id], null, 1);
                array_push($artifacts, ...$single['artifacts']);
            }

            return ['artifacts' => $artifacts, 'next_cursor' => null];
        }

        if ($response->status() === 422 && isset($params['ids'])) {
            return ['artifacts' => [], 'next_cursor' => null];
        }

        if ($response->status() === 404) {
            throw new HttpResponseException(response()->json(['error' => 'Organization not found'], 404));
        }

        if ($response->status() === 403) {
            throw new HttpResponseException(response()->json(['error' => 'Forbidden'], 403));
        }

        return $response->json() ?: ['artifacts' => [], 'next_cursor' => null];
    }

    public function getArtifact(string $orgSlug, string $artifactId): ?array
    {
        if (! $this->baseUrl) {
            return null;
        }

        $response = Http::withToken(WorkerCredential::forOrg($orgSlug))
            ->get(rtrim($this->baseUrl, '/')."/v1/artifacts/{$artifactId}");

        // A missing artifact, another org's artifact, and a private artifact
        // the caller may not see are one 404, so the caller cannot tell them
        // apart and the page is not an existence oracle.
        if ($response->status() === 404) {
            return null;
        }

        if ($response->status() === 403) {
            throw new HttpResponseException(response()->json(['error' => 'Forbidden'], 403));
        }

        $response->throw();

        return $response->json() ?: null;
    }

    public function updateSharing(string $orgSlug, string $artifactId, array $changes): array
    {
        if (! $this->baseUrl) {
            return ['status' => 'not_found', 'sharing' => null, 'edit_access' => null];
        }

        $response = Http::withToken(WorkerCredential::forOrg($orgSlug))
            ->patch(rtrim($this->baseUrl, '/')."/v1/artifacts/{$artifactId}/sharing", $changes);

        if ($response->successful()) {
            return [
                'status' => 'updated',
                'sharing' => $response->json('sharing'),
                'edit_access' => $response->json('edit_access'),
            ];
        }

        return match ($response->status()) {
            // `public_sharing_disabled` is the Worker's distinct refusal for a
            // team that turned public links off, carried as the error code.
            403 => [
                'status' => $response->json('error.code') === 'public_sharing_disabled' ? 'public_disabled' : 'forbidden',
                'sharing' => null,
                'edit_access' => null,
            ],
            404 => ['status' => 'not_found', 'sharing' => null, 'edit_access' => null],
            default => throw new HttpResponseException(response()->json(['error' => 'Artifact service error'], 502)),
        };
    }

    public function revokeArtifact(string $orgSlug, string $artifactId): array
    {
        if (! $this->baseUrl) {
            throw new \Exception('Worker base URL not configured');
        }

        try {
            $response = Http::withToken(WorkerCredential::forOrg($orgSlug))
                ->patch(
                    rtrim($this->baseUrl, '/')."/v1/orgs/{$orgSlug}/artifacts/{$artifactId}",
                    ['revoked_at' => now()->toIso8601String()]
                );
        } catch (ConnectionException $exception) {
            throw new ArtifactServiceUnavailableException('The Worker could not be reached to revoke an artifact.', previous: $exception);
        }

        if ($response->status() === 404) {
            throw new HttpResponseException(response()->json(['error' => 'Artifact not found'], 404));
        }

        if ($response->status() === 403) {
            throw new HttpResponseException(response()->json(['error' => 'Forbidden'], 403));
        }

        if (! $response->successful()) {
            throw new ArtifactServiceUnavailableException("The Worker answered {$response->status()} to a revoke, so it is not confirmed.");
        }

        return $response->json() ?: [];
    }

    public function exportArtifacts(string $orgSlug): array
    {
        if (! $this->baseUrl) {
            throw new \Exception('Worker base URL not configured');
        }

        try {
            $response = Http::withToken(WorkerCredential::forOrg($orgSlug))
                ->get(rtrim($this->baseUrl, '/')."/v1/orgs/{$orgSlug}/export");
        } catch (ConnectionException $exception) {
            throw new ArtifactServiceUnavailableException('The Worker could not be reached to export artifacts.', previous: $exception);
        }

        if ($response->status() === 404) {
            throw new HttpResponseException(response()->json(['error' => 'Organization not found'], 404));
        }

        if ($response->status() === 403) {
            throw new HttpResponseException(response()->json(['error' => 'Forbidden'], 403));
        }

        if ($response->status() === 429) {
            throw new HttpResponseException(response()->json(['error' => 'Rate limited'], 429));
        }

        if (! $response->successful()) {
            throw new ArtifactServiceUnavailableException("The Worker answered {$response->status()} to an export, so it is not confirmed.");
        }

        return $response->json() ?: ['artifacts' => [], 'blobs' => []];
    }

    public function fetchBlob(string $orgSlug, string $sha256): ?string
    {
        if (! $this->baseUrl) {
            throw new \Exception('Worker base URL not configured');
        }

        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            return null;
        }

        $response = Http::withToken(WorkerCredential::forOrg($orgSlug))
            ->get(rtrim($this->baseUrl, '/')."/v1/blobs/{$sha256}");

        if ($response->status() === 404) {
            return null;
        }

        if ($response->status() === 403) {
            throw new HttpResponseException(response()->json(['error' => 'Forbidden'], 403));
        }

        $response->throw();

        return $response->body();
    }

    public function listVersions(string $orgSlug, string $artifactId): ?array
    {
        if (! $this->baseUrl) {
            return null;
        }

        $response = Http::withToken(WorkerCredential::forOrg($orgSlug))
            ->get(rtrim($this->baseUrl, '/')."/v1/artifacts/{$artifactId}/versions");

        // Another organization's artifact is the same 404 as a missing one, so
        // the page can render its not-found state without an existence oracle.
        if ($response->status() === 404) {
            return null;
        }

        if ($response->status() === 403) {
            throw new HttpResponseException(response()->json(['error' => 'Forbidden'], 403));
        }

        $response->throw();

        return $response->json() ?: null;
    }

    public function restoreVersion(
        string $orgSlug,
        string $artifactId,
        int $version,
        ?string $expectedSharing = null,
        ?string $expectedTitle = null,
    ): array {
        if (! $this->baseUrl) {
            return ['status' => 'not_found', 'version' => null];
        }

        $response = Http::withToken(WorkerCredential::forOrg($orgSlug))
            ->post(rtrim($this->baseUrl, '/')."/v1/artifacts/{$artifactId}/versions/{$version}/restore", array_filter([
                'expected_sharing' => $expectedSharing,
                'expected_title' => $expectedTitle,
            ], static fn ($value) => $value !== null));

        if ($response->successful()) {
            return [
                'status' => $response->json('created') ? 'restored' : 'unchanged',
                'version' => is_numeric($response->json('version')) ? (int) $response->json('version') : null,
            ];
        }

        return match ($response->status()) {
            403 => ['status' => 'forbidden', 'version' => null],
            404 => ['status' => 'not_found', 'version' => null],
            409 => ['status' => $response->json('error.details.reason') === 'public_overwrite_requires_confirmation'
                ? 'public_confirmation_required'
                : 'conflict', 'version' => null],
            default => throw new HttpResponseException(response()->json(['error' => 'Artifact service error'], 502)),
        };
    }
}
