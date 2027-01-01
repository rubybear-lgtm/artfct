<?php

namespace App\Services\Artifacts;

use App\Models\Team;
use App\Services\Billing\BundleTooLargeException;
use App\Services\Billing\QuotaExceededException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Publishes an edit to part of one file (RUB-676). The Worker applies it: it
 * holds the bytes and the lock, so the base version check, the match and the
 * write are one step there and the rest of the bundle is never resent.
 */
final class ArtifactEditor
{
    public function __construct(
        private readonly PublishAccounting $accounting,
        private readonly ArtifactTypeResolver $types,
    ) {}

    /**
     * @param  list<array{old_text: string, new_text: string}>  $edits
     * @param  array<string, mixed>  $provenance
     * @param  array{board_id: string, doc_id: string, claim_id: string, idempotency_key: string}|null  $handoffFence
     * @return array{id: string, artifact_type: ?string, tier: ?string, sharing: ?string, version: int, changed: bool, title: ?string, path: string, content: string, content_type: string, handoff_version: ?int}
     *
     * @throws PublishFailedException
     */
    public function edit(
        Team $team,
        string $actor,
        string $credentialToken,
        string $artifactId,
        int $baseVersion,
        ?string $path,
        array $edits,
        array $provenance,
        string $ip,
        string $userAgent,
        ?string $clientName,
        ?string $expectedSharing = null,
        ?string $expectedTitle = null,
        bool $requirePublicConfirmation = true,
        ?array $handoffFence = null,
    ): array {
        try {
            // The Worker knows the bundle's size and enforces its ceiling.
            $this->accounting->assertCanPublish($team, $actor, 0);
        } catch (QuotaExceededException|BundleTooLargeException $exception) {
            throw new PublishFailedException(
                $exception->getMessage().' Use get_usage to inspect current limits and usage, then retry after remediation.',
                $exception->errorCode,
                false,
                'get_usage',
                $exception instanceof QuotaExceededException ? $exception->details : [],
                $artifactId,
            );
        } catch (RequestException|ConnectionException|RuntimeException) {
            throw $this->unavailable($artifactId);
        }

        $workerBaseUrl = config('services.worker.base_url');
        if (! is_string($workerBaseUrl) || $workerBaseUrl === '') {
            throw new PublishFailedException('The artifact service is not configured.', 'configuration_error');
        }

        $referenceId = (string) Str::uuid();
        try {
            $response = Http::withToken($credentialToken)->withHeaders(['X-Artfct-Reference-Id' => $referenceId])->post(
                rtrim($workerBaseUrl, '/')."/v1/artifacts/{$artifactId}/edits",
                array_filter([
                    'base_version' => $baseVersion,
                    'path' => $path,
                    'edits' => $edits,
                    'provenance' => $provenance,
                    'expected_sharing' => $expectedSharing,
                    'expected_title' => $expectedTitle,
                    'require_public_confirmation' => $requirePublicConfirmation,
                    'handoff_fence' => $handoffFence,
                ], fn (mixed $value): bool => $value !== null),
            );
        } catch (\Throwable $exception) {
            report($exception);

            throw $this->unavailable($artifactId, $referenceId);
        }

        if (! $response->successful()) {
            throw $this->refusal($response, $artifactId, $baseVersion, $path, $referenceId);
        }

        $version = (int) $response->json('version');
        $changed = $response->json('changed') === true;
        $editedPath = (string) $response->json('path');
        $content = (string) $response->json('content');
        /** @var list<array{path: string, sha256: string, content_type: string, size_bytes: int}> $files */
        $files = $response->json('files', []);

        if ($changed) {
            $this->accounting->record(
                team: $team,
                actor: $actor,
                artifactId: $artifactId,
                version: $version,
                created: false,
                files: $files,
                countsTowardDaily: true,
                source: 'mcp',
                publisher: null,
                clientName: $clientName,
                ip: $ip,
                userAgent: $userAgent,
            );
        }

        // The type is inferred from the entrypoint, so only an edit to that
        // file can change it.
        $artifactType = $changed && $editedPath === $response->json('entrypoint')
            ? $this->types->record($team, $artifactId, $content, null)->value
            : ($this->types->typesFor($team, [$artifactId])[$artifactId] ?? null);

        $title = $response->json('title');
        $tier = $response->json('tier');
        $sharing = $response->json('sharing');

        $handoffVersion = $response->json('handoff_version');

        return [
            'id' => $artifactId,
            'artifact_type' => $artifactType,
            'tier' => is_string($tier) ? $tier : null,
            'sharing' => is_string($sharing) ? $sharing : null,
            'version' => $version,
            'changed' => $changed,
            'title' => is_string($title) ? $title : null,
            'path' => $editedPath,
            'content' => $content,
            'content_type' => (string) (array_column($files, 'content_type', 'path')[$editedPath] ?? ''),
            'handoff_version' => is_numeric($handoffVersion) ? (int) $handoffVersion : null,
        ];
    }

    private function unavailable(string $artifactId, ?string $referenceId = null, ?Response $response = null): PublishFailedException
    {
        $details = WorkerWriteFailure::details($referenceId ?? (string) Str::uuid(), 'edit', $response);
        WorkerWriteFailure::log($details);

        return new PublishFailedException('The artifact service is temporarily unavailable. Check the live version with get_artifact before you retry.', 'upstream_unavailable', true, 'get_artifact', $details, $artifactId);
    }

    private function refusal(Response $response, string $artifactId, int $baseVersion, ?string $path, string $referenceId): PublishFailedException
    {
        if ($response->status() >= 500 || $response->status() === 408) {
            return $this->unavailable($artifactId, $referenceId, $response);
        }

        $workerDetails = WorkerWriteFailure::details($referenceId, 'edit', $response);
        WorkerWriteFailure::log($workerDetails);
        $code = $response->json('error.code');
        $details = (array) $response->json('error.details', []);
        $index = $details['edit_index'] ?? null;
        $which = is_int($index) ? 'edits['.$index.']' : 'One edit';
        $editDetails = ['artifact_id' => $artifactId, 'edit_index' => $index];
        $file = $path === null ? 'the entrypoint' : "[{$path}]";

        $failure = match (true) {
            $code === 'actor_id_required' => new PublishFailedException((string) ($response->json('error.message') ?? 'A credential with a signed actor_id claim is required.'), 'actor_id_required', false, null, [], $artifactId),
            $code === 'idempotency_conflict' => new PublishFailedException((string) $response->json('error.message'), 'idempotency_conflict', false, null, $details, $artifactId),
            $code === 'claim_fenced' => new PublishFailedException((string) ($response->json('error.message') ?? 'Handoff claim is expired, taken over, or fenced.'), 'claim_fenced', false, null, $details, $artifactId),
            $code === 'stale_base' => $this->staleBase($artifactId, $baseVersion, (int) ($details['live_version'] ?? 0)),
            $code === 'edit_no_match' => new PublishFailedException("{$which}: old_text was not found in {$file}. Nothing was published. Copy it exactly from read_artifact with format source, including whitespace and line breaks.", 'edit_no_match', false, 'read_artifact', $editDetails, $artifactId),
            $code === 'edit_ambiguous_match' => new PublishFailedException("{$which}: old_text occurs more than once in {$file}. Nothing was published. Include more of the surrounding text so that it matches one place.", 'edit_ambiguous_match', false, 'read_artifact', $editDetails, $artifactId),
            $code === 'file_not_found' => new PublishFailedException('That file is not in the artifact. Nothing was published. The paths field lists its files.', 'file_not_found', false, 'read_artifact', ['artifact_id' => $artifactId, 'paths' => $details['paths'] ?? []], $artifactId),
            $code === 'file_not_text' => new PublishFailedException('That file is not UTF-8 text, so it cannot be edited. Replace it with deploy_artifact.', 'file_not_text', false, 'deploy_artifact', [], $artifactId),
            $code === 'validation_failed' => new PublishFailedException((string) ($response->json('error.message') ?? "The edit to {$file} failed validation."), 'validation_failed', false, 'read_artifact', array_filter(['artifact_id' => $artifactId, 'path' => $path], fn (mixed $v): bool => $v !== null), $artifactId),
            $code === 'quota_exceeded' => new PublishFailedException('This workspace has reached a limit. Use get_usage to see which.', 'quota_exceeded', false, 'get_usage', [], $artifactId),
            $code === 'forbidden' => new PublishFailedException('You can only edit artifacts you own or that are shared with you for editing.', 'edit_forbidden', false, null, [], $artifactId),
            $code === 'version_conflict' && ($details['reason'] ?? null) === 'public_overwrite_requires_confirmation' => new PublishFailedException((string) ($response->json('error.message') ?? 'Updating a live public artifact requires expected_sharing: "public".'), 'public_overwrite_requires_confirmation', false, 'get_artifact', $details, $artifactId),
            $code === 'version_conflict' => new PublishFailedException('Another version was being published at the same time. Check the live version with get_artifact, then retry.', 'version_conflict', true, 'get_artifact', [], $artifactId),
            $response->status() === 404 => new PublishFailedException('That artifact was not found in the authenticated workspace.', 'artifact_not_found', false, null, [], $artifactId),
            $response->status() === 413 => new PublishFailedException('The edited file or bundle would be too large.', 'payload_too_large', false, null, [], $artifactId),
            $response->status() === 429 => new PublishFailedException('The workspace is publishing too quickly. Retry shortly.', 'rate_limited', true, null, [], $artifactId),
            default => new PublishFailedException('The artifact service could not accept this edit.', 'edit_rejected', false, null, [], $artifactId),
        };

        return new PublishFailedException(
            $failure->getMessage(),
            $failure->errorCode,
            $failure->retryable,
            $failure->nextAction,
            $workerDetails + $failure->details,
            $failure->artifactId,
        );
    }

    private function staleBase(string $artifactId, int $baseVersion, int $liveVersion): PublishFailedException
    {
        $details = ['artifact_id' => $artifactId, 'base_version' => $baseVersion, 'live_version' => $liveVersion, 'current_version' => $liveVersion];

        if ($baseVersion > $liveVersion) {
            return new PublishFailedException("base_version {$baseVersion} is ahead of the live version {$liveVersion}. Nothing was published.", 'invalid_request', false, 'read_artifact', $details, $artifactId);
        }

        return new PublishFailedException("This artifact is now at version {$liveVersion}, but your edit was built on version {$baseVersion}. Nothing was published. Read version {$liveVersion} with read_artifact and format source, then edit again with base_version {$liveVersion}.", 'stale_base', false, 'read_artifact', $details, $artifactId);
    }
}
