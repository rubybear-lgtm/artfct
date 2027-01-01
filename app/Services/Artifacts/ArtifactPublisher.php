<?php

namespace App\Services\Artifacts;

use App\Enums\LicenseStatus;
use App\Mcp\Support\McpTelemetry;
use App\Models\Collection;
use App\Services\Billing\BundleTooLargeException;
use App\Services\Billing\PlanGate;
use App\Services\Billing\QuotaExceededException;
use App\Services\Collections\CollectionService;
use App\Services\Indexing\ExtractionHeuristics;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The publish core shared by `deploy_artifact` and template pulls (spec 21).
 * Takes an explicit team, actor and Worker credential instead of reading
 * `McpContext`, so a library pull with no MCP connection publishes through
 * the same path: quota check, daily publish limit, the Worker create and file
 * uploads, audit event, analytics event.
 *
 * Returns the Worker-reported fields; the caller builds its own link
 * (`view_url`), because an MCP caller and a browser session link differently.
 * Failures throw {@see PublishFailedException} carrying the machine-readable
 * error the caller renders in its own shape.
 */
final class ArtifactPublisher
{
    public function __construct(
        private readonly PublishAccounting $accounting,
        private readonly CollectionService $collections,
        private readonly ArtifactTypeResolver $types,
        private readonly McpTelemetry $telemetry,
    ) {}

    /**
     * @return array{id: string, artifact_type: string, tier: mixed, url: mixed, sharing: ?string, version: int, created: bool, title: ?string, organization: string, collection_id?: int, collection?: string, handoff_version?: int}
     *
     * @throws PublishFailedException
     */
    public function publish(ArtifactPublish $command): array
    {
        $team = $command->team;
        $actor = $command->actor;
        $files = $command->files;
        $entrypoint = $command->entrypoint;
        $versionPublish = $command->artifactId !== null;
        $artifactIdInput = $command->artifactId;

        $totalBytes = 0;
        foreach ($files as $file) {
            $totalBytes += strlen($file['bytes']);
        }
        $entryBytes = $files[$entrypoint]['bytes'] ?? '';
        $typeSourceBytes = $entryBytes;

        if (! PlanGate::canPublish($team)) {
            $status = PlanGate::licenseState()->status;
            $code = $status === LicenseStatus::Invalid ? 'license_invalid' : 'license_expired';
            $message = $status === LicenseStatus::Invalid
                ? 'Enterprise license signature is invalid. New publishes and workspace database writes are paused; existing artifacts remain readable.'
                : 'Enterprise license expired beyond the 30-day grace period. New publishes and workspace database writes are paused; existing artifacts remain readable.';
            $this->fail($command, $code, $message);
        }

        try {
            $this->accounting->assertCanPublish($team, $actor, $totalBytes);
        } catch (QuotaExceededException $exception) {
            $this->fail($command, $exception->errorCode, $exception->getMessage().' Use get_usage to inspect current limits and usage, then retry after remediation.', false, 'get_usage', $exception->details);
        } catch (BundleTooLargeException $exception) {
            $this->fail($command, $exception->errorCode, $exception->getMessage().' Use get_usage to inspect current limits and usage, then retry after remediation.', false, 'get_usage');
        } catch (RequestException|ConnectionException|RuntimeException) {
            $this->fail($command, 'upstream_unavailable', 'The artifact service is temporarily unavailable.', true);
        }

        $workerBaseUrl = config('services.worker.base_url');
        if (! is_string($workerBaseUrl) || $workerBaseUrl === '') {
            $this->fail($command, 'configuration_error', 'The artifact service is not configured.');
        }
        $baseUrl = rtrim($workerBaseUrl, '/');
        $token = $command->credentialToken;
        $title = $command->title;
        $description = $command->description;

        if (! $versionPublish && $command->sharing === 'public' && ! $team->allowsPublicSharing()) {
            $this->fail($command, 'public_sharing_disabled', 'Public sharing is disabled for this workspace.');
        }

        try {
            $payload = [
                'thumbnail' => 'https://artfct.dev/og-image.svg',
                'preview_blurred' => false,
                'manifest' => [
                    'entrypoint' => $entrypoint,
                    'files' => array_values(array_map(fn (array $file): array => [
                        'path' => $file['path'],
                        'content_type' => $file['content_type'],
                        'size_bytes' => strlen($file['bytes']),
                        'sha256' => $file['sha256'],
                    ], $files)),
                    'external_origins' => [],
                ],
                'provenance' => $command->provenance,
            ];

            // A db-backed artifact declares its collections (and, on a pull,
            // its seed rows) in the manifest; the Worker seeds once per new
            // artifact id and never copies live rows. `dbGiven` distinguishes
            // omitted (keep the Worker's declaration) from explicit null
            // (remove the endpoint).
            if ($command->dbGiven) {
                $payload['manifest']['db'] = $command->db;
            }

            // Version publishes omit title/description unless the caller sent
            // them, so a previous description is not wiped by a title fallback.
            if (! $versionPublish || $command->titleProvided) {
                $payload['title'] = $title;
            }
            if (! $versionPublish || $command->descriptionProvided) {
                $payload['description'] = $description;
            }

            // A new version keeps the artifact's existing sharing, so those
            // fields are deliberately absent from a version request.
            if ($versionPublish) {
                if ($command->baseVersion !== null) {
                    $payload['base_version'] = $command->baseVersion;
                }
                if ($command->expectedSharing !== null) {
                    $payload['expected_sharing'] = $command->expectedSharing;
                }
                if ($command->expectedTitle !== null) {
                    $payload['expected_title'] = $command->expectedTitle;
                }
                $payload['require_public_confirmation'] = $command->requirePublicConfirmation;
                if ($command->mode === 'patch') {
                    $payload['mode'] = 'patch';
                    if ($command->remove !== []) {
                        $payload['remove'] = $command->remove;
                    }
                }
                if ($command->handoffFence !== null) {
                    $payload['handoff_fence'] = $command->handoffFence;
                }
            }

            if (! $versionPublish) {
                $payload = [
                    'mode' => 'permanent',
                    // `tier` is the deprecated alias: the tier sent always
                    // matches the sharing so an older Worker that only knows
                    // `tier` still accepts it.
                    'tier' => $this->tierForSharing($command->sharing),
                    'sharing' => $command->sharing,
                    'edit_access' => $command->editAccess,
                ] + $payload;
            }

            $created = Http::withToken($token)->post(
                $versionPublish ? $baseUrl.'/v1/artifacts/'.$artifactIdInput.'/versions' : $baseUrl.'/v1/artifacts',
                $payload,
            );

            $uploadedHandoffVersion = null;
            if ($created->successful()) {
                $uploaded = [];
                foreach ((array) $created->json('missing_files', []) as $missing) {
                    $file = collect($files)->firstWhere('sha256', $missing);
                    if ($file === null || isset($uploaded[$missing])) {
                        continue;
                    }
                    $uploaded[$missing] = true;

                    $uploadUrl = $baseUrl.'/v1/artifacts/'.$created->json('id').'/files/'.$missing;
                    $createdVersion = (int) $created->json('version');
                    if ($versionPublish && $createdVersion > 1) {
                        $uploadUrl .= '?version='.$createdVersion;
                    }

                    $upload = Http::withToken($token)
                        ->withBody($file['bytes'], $file['content_type'])
                        ->put($uploadUrl);

                    if ($upload->successful()) {
                        $hvHeader = $upload->header('X-Artfct-Handoff-Version');
                        $hvJson = $upload->json('handoff_version');
                        if (is_numeric($hvHeader)) {
                            $uploadedHandoffVersion = (int) $hvHeader;
                        } elseif (is_numeric($hvJson)) {
                            $uploadedHandoffVersion = (int) $hvJson;
                        }
                    }

                    if (! $upload->successful()) {
                        if ($versionPublish && $upload->status() === 401 && $upload->json('error.code') === 'actor_id_required') {
                            $this->fail($command, 'actor_id_required', (string) ($upload->json('error.message') ?? 'A credential with a signed actor_id claim is required.'), false, null, [], $artifactIdInput);
                        }
                        if ($versionPublish && $upload->status() === 409) {
                            $errorCode = $upload->json('error.code');
                            $details = is_array($upload->json('error.details')) ? $upload->json('error.details') : [];
                            if ($errorCode === 'idempotency_conflict') {
                                $this->fail($command, 'idempotency_conflict', (string) $upload->json('error.message'), false, null, $details, $artifactIdInput);
                            }
                            if ($errorCode === 'claim_fenced') {
                                $this->fail($command, 'claim_fenced', (string) ($upload->json('error.message') ?? 'Handoff claim is expired, taken over, or fenced.'), false, null, $details, $artifactIdInput);
                            }
                            if ($errorCode === 'stale_base') {
                                $liveVersion = (int) ($details['live_version'] ?? 0);
                                if ($command->baseVersion !== null) {
                                    $this->fail($command, 'stale_base', "This artifact is now at version {$liveVersion}, but your change was built on version {$command->baseVersion}. Read the live source with read_artifact and format source, or make your change with edit_artifact, using base_version {$liveVersion}. Never publish the plain text read_artifact returns by default: it has lost its formatting.", false, 'read_artifact', [
                                        'artifact_id' => $artifactIdInput,
                                        'base_version' => $command->baseVersion,
                                        'live_version' => $liveVersion,
                                        'current_version' => $liveVersion,
                                    ], $artifactIdInput);
                                }

                                $this->fail($command, 'version_conflict', 'Another version was published while preparing this patch. Retry from the latest version.', true, null, [], $artifactIdInput);
                            }

                            $this->fail($command, 'version_conflict', 'Another version was being published at the same time. Retry the deployment.', true, null, [], $artifactIdInput);
                        }

                        $this->fail($command, 'deployment_rejected', 'The artifact service could not store the artifact content.', true, null, [], (string) $created->json('id'));
                    }
                }
            }
        } catch (PublishFailedException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $this->fail($command, 'upstream_unavailable', 'The artifact service is temporarily unavailable.', true, null, [], $artifactIdInput);
        }

        /** @var Response $created */
        // The Worker names the accepted artifact's id, so a later failure can
        // clean the pending artifact up; refusals name none.
        $partialId = $created->json('id');
        $partialId = is_string($partialId) && $partialId !== '' ? $partialId : null;

        if ($created->status() === 429) {
            $this->fail($command, 'rate_limited', 'The workspace is publishing too quickly. Retry shortly.', true, null, [], $partialId);
        }

        if ($created->status() === 403 && $created->json('error.code') === 'quota_exceeded') {
            $this->fail($command, 'quota_exceeded', 'This workspace has reached a limit. Use get_usage to see which.', false, 'get_usage', [], $partialId);
        }

        if ($created->status() === 403 && $created->json('error.code') === 'public_sharing_disabled') {
            $this->fail($command, 'public_sharing_disabled', 'Your team has turned off public links. Publish it with sharing set to team or private instead.', false, null, [], $partialId);
        }

        if ($versionPublish && $created->status() === 403 && $created->json('error.code') === 'forbidden') {
            $this->fail($command, 'edit_forbidden', 'You can only publish new versions of artifacts you own or that are shared with you for editing. Publish it as a new artifact instead by calling deploy_artifact without artifact_id.', false, null, [], $artifactIdInput);
        }

        if ($versionPublish && $created->status() === 404) {
            $this->fail($command, 'artifact_not_found', 'That artifact was not found in the authenticated workspace.', false, null, [], $artifactIdInput);
        }

        if ($versionPublish && $created->status() === 401 && $created->json('error.code') === 'actor_id_required') {
            $this->fail($command, 'actor_id_required', (string) ($created->json('error.message') ?? 'A credential with a signed actor_id claim is required.'), false, null, [], $artifactIdInput);
        }

        if ($versionPublish && $created->status() === 422 && $created->json('error.code') === 'immutable_collection_protection') {
            $this->fail($command, 'immutable_collection_protection', (string) ($created->json('error.message') ?? 'A protected_handoffs collection cannot be removed or downgraded.'), false, null, [], $artifactIdInput);
        }

        if ($versionPublish && $created->status() === 409) {
            $errorCode = $created->json('error.code');
            $details = is_array($created->json('error.details')) ? $created->json('error.details') : [];
            if ($errorCode === 'idempotency_conflict') {
                $this->fail($command, 'idempotency_conflict', (string) $created->json('error.message'), false, null, $details, $artifactIdInput);
            }
            if ($errorCode === 'claim_fenced') {
                $this->fail($command, 'claim_fenced', (string) ($created->json('error.message') ?? 'Handoff claim is expired, taken over, or fenced.'), false, null, $details, $artifactIdInput);
            }
            if ($errorCode === 'stale_base') {
                $liveVersion = (int) ($details['live_version'] ?? 0);
                $baseVersion = (int) ($command->baseVersion ?? 0);
                if ($liveVersion > 0 && $baseVersion > $liveVersion) {
                    $this->fail($command, 'invalid_request', "base_version {$baseVersion} is ahead of the live version {$liveVersion}. Read the live version with read_artifact or get_artifact, then publish with that version as base_version.", false, 'get_artifact', ['artifact_id' => $artifactIdInput, 'base_version' => $baseVersion, 'live_version' => $liveVersion], $artifactIdInput);
                }
                $this->fail($command, 'stale_base', "This artifact is now at version {$liveVersion}, but your change was built on version {$baseVersion}. Read the live source with read_artifact and format source, or make your change with edit_artifact, using base_version {$liveVersion}. Never publish the plain text read_artifact returns by default: it has lost its formatting.", false, 'read_artifact', [
                    'artifact_id' => $artifactIdInput,
                    'base_version' => $baseVersion,
                    'live_version' => $liveVersion,
                    'current_version' => $liveVersion,
                ], $artifactIdInput);
            }
            if (($details['reason'] ?? null) === 'public_overwrite_requires_confirmation') {
                $this->fail($command, 'public_overwrite_requires_confirmation', (string) ($created->json('error.message') ?? 'Updating a live public artifact requires expected_sharing: "public".'), false, 'get_artifact', $details, $artifactIdInput);
            }
            $this->fail($command, 'version_conflict', 'Another version was being published at the same time. Retry the deployment.', true, null, [], $artifactIdInput);
        }

        if (! $created->successful()) {
            $this->fail($command, 'deployment_rejected', 'The artifact service could not accept this deployment.', false, null, [], $partialId);
        }

        $artifactId = (string) $created->json('id');
        $tier = $created->json('tier');
        $version = (int) $created->json('version');
        // Product `created` means "brand-new artifact", not "Worker inserted a
        // version row". Version publishes are always created:false (RUB-516),
        // even when a legacy Worker still reports created:true on 201.
        $wasCreated = ! $versionPublish;

        $this->telemetry($command, 'success', $artifactId);
        // Daily quota: new artifacts always count. Version publishes count only
        // when the Worker wrote a new version (HTTP 201); identical-content
        // no-ops return 200 and must not burn the cap. In patch mode the
        // request only holds partial files (or none for remove-only patches),
        // so fingerprint the resulting version id to prevent bypassing the cap.
        $accountingFiles = $command->mode === 'patch' && $created->status() === 201
            ? [['path' => '__patch_version__', 'sha256' => hash('sha256', "patch:{$artifactId}:v{$version}")]]
            : array_values($files);
        // Worker create (including identical-content republish) returns 201,
        // so artifact_created is decided in accounting from artifact_types.

        $this->accounting->record(
            team: $team,
            actor: $actor,
            artifactId: $artifactId,
            version: $version,
            created: $wasCreated,
            files: $accountingFiles,
            countsTowardDaily: ! $versionPublish || $created->status() === 201,
            source: $command->source,
            publisher: $command->publisher,
            clientName: $command->clientName,
            ip: $command->ip,
            userAgent: $command->userAgent,
        );

        $artifactType = $this->types->record(
            $team,
            $artifactId,
            $typeSourceBytes,
            $command->declaredType,
            keepExistingWhenEmpty: $command->mode === 'patch',
        );

        $result = [
            'id' => $artifactId,
            'artifact_type' => $artifactType->value,
            'tier' => $tier,
            'url' => $created->json('url'),
            'sharing' => $this->sharingFromResponse($created->json('sharing'), is_string($tier) ? $tier : null),
            'version' => $version,
            'created' => $wasCreated,
            'title' => $this->publishedTitle($command, $created),
            'organization' => $team->slug,
        ];

        $handoffVersion = $created->json('handoff_version');
        if (is_numeric($handoffVersion)) {
            $result['handoff_version'] = (int) $handoffVersion;
        } elseif ($uploadedHandoffVersion !== null) {
            $result['handoff_version'] = $uploadedHandoffVersion;
        }

        if ($command->collection instanceof Collection) {
            try {
                $this->collections->addArtifact($command->collection, $artifactId);
            } catch (\Throwable $exception) {
                report($exception);
                $this->fail($command, 'collection_mutation_failed', 'The artifact was published, but it could not be added to that collection. Retry with add_collection_artifact.', true, 'add_collection_artifact', ['id' => $artifactId, 'collection_id' => $command->collection->id], $artifactId);
            }

            $result['collection_id'] = $command->collection->id;
            $result['collection'] = $command->collection->name;
        }

        return $result;
    }

    /**
     * The artifact's title after the publish. An update that sends no title
     * keeps the stored one, which only the Worker knows: never report a title
     * guessed from the new content, because it was not saved.
     */
    private function publishedTitle(ArtifactPublish $command, Response $created): ?string
    {
        $stored = $created->json('title');

        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        return $command->artifactId === null || $command->titleProvided ? $command->title : null;
    }

    /**
     * @param  array<string, mixed>  $details
     *
     * @throws PublishFailedException
     */
    private function fail(ArtifactPublish $command, string $code, string $message, bool $retryable = false, ?string $nextAction = null, array $details = [], ?string $artifactId = null): never
    {
        if ($code !== 'configuration_error') {
            $outcome = match ($code) {
                'upstream_unavailable', 'deployment_rejected' => 'error',
                default => $code,
            };
            $this->telemetry($command, $outcome, $artifactId);
        }

        throw new PublishFailedException($message, $code, $retryable, $nextAction, $details, $artifactId);
    }

    private function telemetry(ArtifactPublish $command, string $outcome, ?string $artifactId): void
    {
        if (! $command->recordTelemetry) {
            return;
        }

        $this->telemetry->record($command->tool, $outcome, $command->startedAt, $artifactId);
    }

    /** The `tier` an older Worker still understands, derived from `sharing`. */
    private function tierForSharing(string $sharing): string
    {
        return match ($sharing) {
            'public' => 'public',
            'private' => 'private',
            default => 'secure',
        };
    }

    /**
     * The sharing to report: the Worker's own value when it returned one, else
     * the tier mapped to its sharing name (`secure` = `team`).
     */
    private function sharingFromResponse(mixed $sharing, ?string $tier): ?string
    {
        if (is_string($sharing) && $sharing !== '') {
            return $sharing;
        }

        return match ($tier) {
            'secure' => 'team',
            'public' => 'public',
            'private' => 'private',
            default => null,
        };
    }

    public static function extractTitle(string $html): string
    {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $matches) === 1) {
            $title = trim(strip_tags($matches[1]));

            if ($title !== '') {
                return Str::limit($title, 200, '');
            }
        }

        $heading = ExtractionHeuristics::titleFromHtml($html);
        if ($heading !== null) {
            return Str::limit($heading, 200, '');
        }

        return 'Untitled artifact';
    }

    /** The media type for a bundle path, inferred from its extension. */
    public static function contentTypeFor(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'html', 'htm' => 'text/html; charset=utf-8',
            'md', 'markdown' => 'text/markdown; charset=utf-8',
            'css' => 'text/css',
            'js', 'mjs' => 'text/javascript',
            'json' => 'application/json',
            'csv' => 'text/csv; charset=utf-8',
            'txt' => 'text/plain; charset=utf-8',
            'wasm' => 'application/wasm',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
            'otf' => 'font/otf',
            default => 'application/octet-stream',
        };
    }
}
