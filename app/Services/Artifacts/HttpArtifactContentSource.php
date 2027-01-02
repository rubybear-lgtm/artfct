<?php

namespace App\Services\Artifacts;

use App\Contracts\ArtifactContentSource;
use App\Enums\TeamRole;
use App\Services\Auth\OrgJwtService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Calls the Worker's `GET /v1/orgs/{org}/artifacts/{id}/content` with the
 * org token (no user session: this runs from the worker-event handler).
 */
final class HttpArtifactContentSource implements ArtifactContentSource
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

    public function fetch(string $orgSlug, string $artifactId, ?int $timeoutSeconds = null): ?array
    {
        if (! $this->baseUrl) {
            throw new \RuntimeException('Worker base URL not configured');
        }

        $timeout = $timeoutSeconds ?? 15;
        $response = $this->request($orgSlug, $timeout)
            ->get(rtrim($this->baseUrl, '/')."/v1/orgs/{$orgSlug}/artifacts/{$artifactId}/content");

        if ($response->status() === 404) {
            return null;
        }

        $response->throw();

        $version = $response->json('version');
        $sharing = $response->json('sharing');
        $ownerUserId = $response->json('owner_user_id');
        $contentType = $response->json('content_type');

        return [
            'html' => (string) $response->json('content'),
            'content_type' => is_string($contentType) ? $contentType : null,
            'version' => is_numeric($version) ? (int) $version : null,
            // The Worker's `public`/`secure` tier. The open route reads it to
            // decide whether there is a token to mint at all, so it travels
            // with the content rather than costing a second round trip.
            'tier' => $response->json('tier'),
            // The Worker's sharing level and owner. Server-side callers apply
            // the Private rule themselves (`ArtifactVisibility`); an absent or
            // unknown value fails closed to private there.
            'sharing' => is_string($sharing) ? $sharing : null,
            'owner_user_id' => is_string($ownerUserId) ? $ownerUserId : null,
            // The bundle's files for the current version. An older Worker omits
            // the list; null then tells a packer to refuse rather than guess.
            'entrypoint' => is_string($response->json('entrypoint')) ? $response->json('entrypoint') : null,
            'files' => $this->bundleFiles($response->json('files')),
            'provenance' => [
                'agent' => $response->json('provenance.agent'),
                'repo_url' => $response->json('provenance.repo_url'),
                'commit_sha' => $response->json('provenance.commit_sha'),
            ],
        ];
    }

    public function fetchVersion(string $orgSlug, string $artifactId, int $version, ?int $timeoutSeconds = null): ?string
    {
        if (! $this->baseUrl) {
            throw new \RuntimeException('Worker base URL not configured');
        }

        // The Worker's source read takes the org credential and `artifacts:read`
        // (edit_routes.rs get_source) and returns the entrypoint of one completed
        // version. A version that is pending or was never published is a 404.
        $timeout = $timeoutSeconds ?? 15;
        $response = $this->request($orgSlug, $timeout)
            ->get(rtrim($this->baseUrl, '/')."/v1/artifacts/{$artifactId}/source", ['version' => $version]);

        if ($response->status() === 404) {
            return null;
        }

        $response->throw();

        $content = $response->json('content');

        return is_string($content) ? $content : null;
    }

    /**
     * Same token and timeouts as every server-side read. The org token carries
     * the explicit `artifacts:read_private` scope a private-tier read needs;
     * the Private rule itself is applied by each caller that shows or links
     * what comes back (`ArtifactVisibility`).
     */
    private function request(string $orgSlug, int $timeout): PendingRequest
    {
        $token = OrgJwtService::default()
            ->mintFor($orgSlug, 'system', TeamRole::Member, scopes: ['artifacts:read', 'artifacts:read_private'])['token'];

        // Tighter than the HTTP client's 10s connect / 30s total defaults, and
        // under Octane's 30s `max_execution_time`, so a slow Worker releases
        // the thread with a handled 503 instead of being killed mid-request:
        // four threads each stuck waiting is a full outage of the web service.
        return Http::withToken($token)
            ->connectTimeout(min(5, $timeout))
            ->timeout($timeout);
    }

    /**
     * @return ?list<array{path: string, sha256: string, content_type: string, size_bytes: int}>
     */
    private function bundleFiles(mixed $files): ?array
    {
        if (! is_array($files)) {
            return null;
        }

        $bundleFiles = [];
        foreach ($files as $file) {
            if (! is_array($file) || ! is_string($file['path'] ?? null) || ! is_string($file['sha256'] ?? null)) {
                return null;
            }

            $bundleFiles[] = [
                'path' => $file['path'],
                'sha256' => $file['sha256'],
                'content_type' => is_string($file['content_type'] ?? null) ? $file['content_type'] : 'application/octet-stream',
                'size_bytes' => is_numeric($file['size_bytes'] ?? null) ? (int) $file['size_bytes'] : 0,
            ];
        }

        return $bundleFiles;
    }
}
