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
use Illuminate\Http\Client\Pool;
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
    private const UPLOAD_CONCURRENCY = 8;

    private const UPLOAD_MAX_ATTEMPTS = 4;

    /**
     * Seconds kept in reserve between the publish budget deadline and
     * Octane's `max_execution_time` (30s in `config/octane.php`), for the
     * accounting writes and response rendering that run after the last
     * Worker call. The budget itself is Octane's limit minus this margin,
     * so the whole publish, including a request still in flight at the
     * deadline, finishes before Octane can kill it.
     */
    private const PUBLISH_BUDGET_MARGIN_SECONDS = 3.0;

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
        $deadline = $this->publishDeadline();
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

        $referenceId = (string) Str::uuid();
        $createdArtifactId = $artifactIdInput;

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
                // A stale Worker still honors this legacy flag. New Workers
                // ignore it and enforce public confirmation unconditionally.
                $payload['require_public_confirmation'] = true;
                if ($command->baseVersion !== null) {
                    $payload['base_version'] = $command->baseVersion;
                }
                if ($command->expectedSharing !== null) {
                    $payload['expected_sharing'] = $command->expectedSharing;
                }
                if ($command->expectedTitle !== null) {
                    $payload['expected_title'] = $command->expectedTitle;
                }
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

            // The create gets whatever budget remains, not a fixed slice:
            // a many-file create is legitimate work whose cost follows the
            // manifest, and aborting it early only orphans the pending
            // artifact the Worker may still finish. If the budget is
            // already spent, fail structured instead of starting a call
            // Octane would kill mid-flight.
            $remaining = $this->remainingSeconds($deadline);
            if ($remaining <= 0.05) {
                $this->fail($command, 'upstream_unavailable', 'The artifact service is temporarily unavailable.', true, null, ['reference_id' => $referenceId], $createdArtifactId);
            }

            $createUrl = $versionPublish ? $baseUrl.'/v1/artifacts/'.$artifactIdInput.'/versions' : $baseUrl.'/v1/artifacts';
            // Only retry an explicit Worker contention refusal (no reservation
            // was accepted). A timeout or generic 5xx may have committed.
            for ($attempt = 1; ; $attempt++) {
                $created = Http::withToken($token)
                    ->withHeaders(['X-Artfct-Reference-Id' => $referenceId])
                    ->timeout($remaining)
                    ->connectTimeout(min(5.0, $remaining))
                    ->post($createUrl, $payload);

                if ($attempt >= 3 || ! WorkerWriteFailure::isContention($created)) {
                    break;
                }

                $remaining = $this->remainingSeconds($deadline);
                if ($remaining <= 0.25) {
                    break;
                }
                usleep(100_000 * $attempt);
                $remaining = $this->remainingSeconds($deadline);
                if ($remaining <= 0.05) {
                    break;
                }
            }

            $uploadedHandoffVersion = null;
            if ($created->successful()) {
                $createdId = (string) $created->json('id');
                if ($createdId !== '') {
                    $createdArtifactId = $createdId;
                }
                $createdVersion = (int) $created->json('version');

                // The Worker reserved this version number when the create
                // POST returned (MAX(version) + 1, including pending rows),
                // and a pending version only promotes once every file is
                // uploaded. A failed upload therefore leaves the previous
                // version authoritative (the pending one expires unpromoted
                // after an hour), and the consumed number is never reused:
                // gaps in version numbers after a failed attempt are expected.
                /** @var list<array{hash: string, url: string, file: array{path: string, bytes: string, content_type: string, sha256: string}}> $pendingUploads */
                $pendingUploads = [];
                $seenHashes = [];
                foreach ((array) $created->json('missing_files', []) as $missing) {
                    if (! is_string($missing) || isset($seenHashes[$missing])) {
                        continue;
                    }
                    $file = collect($files)->firstWhere('sha256', $missing);
                    if ($file === null) {
                        continue;
                    }
                    $seenHashes[$missing] = true;

                    $uploadUrl = $baseUrl.'/v1/artifacts/'.$createdId.'/files/'.$missing;
                    if ($versionPublish && $createdVersion > 1) {
                        $uploadUrl .= '?version='.$createdVersion;
                    }

                    $pendingUploads[] = ['hash' => $missing, 'url' => $uploadUrl, 'file' => $file];
                }

                $uploadedHandoffVersion = $this->uploadMissingFiles($pendingUploads, $command, $token, $createdId, $createdVersion, $referenceId, $deadline);
            }
        } catch (PublishFailedException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $details = WorkerWriteFailure::details($referenceId, 'publish');
            WorkerWriteFailure::log($details);
            $this->fail($command, 'upstream_unavailable', 'The artifact service is temporarily unavailable. Check whether the publish completed before retrying.', true, $versionPublish ? 'get_artifact' : 'list_artifacts', $details, $createdArtifactId);
        }

        /** @var Response $created */
        // The Worker names the accepted artifact's id, so a later failure can
        // clean the pending artifact up; refusals name none.
        $partialId = $created->json('id');
        $partialId = is_string($partialId) && $partialId !== '' ? $partialId : null;

        $workerDetails = $created->successful()
            ? []
            : WorkerWriteFailure::details($referenceId, $versionPublish ? 'reserve_version' : 'create', $created);
        if ($workerDetails !== []) {
            WorkerWriteFailure::log($workerDetails);
        }

        if ($created->status() === 429) {
            $this->fail($command, 'rate_limited', 'The workspace is publishing too quickly. Retry shortly.', true, null, $workerDetails, $partialId);
        }

        if ($created->status() === 403 && $created->json('error.code') === 'quota_exceeded') {
            $this->fail($command, 'quota_exceeded', 'This workspace has reached a limit. Use get_usage to see which.', false, 'get_usage', $workerDetails, $partialId);
        }

        if ($created->status() === 403 && $created->json('error.code') === 'public_sharing_disabled') {
            $this->fail($command, 'public_sharing_disabled', 'Your team has turned off public links. Publish it with sharing set to team or private instead.', false, null, $workerDetails, $partialId);
        }

        if ($versionPublish && $created->status() === 403 && $created->json('error.code') === 'forbidden') {
            $this->fail($command, 'edit_forbidden', 'You can only publish new versions of artifacts you own or that are shared with you for editing. Publish it as a new artifact instead by calling deploy_artifact without artifact_id.', false, null, $workerDetails, $artifactIdInput);
        }

        if ($versionPublish && $created->status() === 404) {
            $this->fail($command, 'artifact_not_found', 'That artifact was not found in the authenticated workspace.', false, null, $workerDetails, $artifactIdInput);
        }

        if ($versionPublish && $created->status() === 401 && $created->json('error.code') === 'actor_id_required') {
            $this->fail($command, 'actor_id_required', (string) ($created->json('error.message') ?? 'A credential with a signed actor_id claim is required.'), false, null, $workerDetails, $artifactIdInput);
        }

        if ($versionPublish && $created->status() === 422 && $created->json('error.code') === 'immutable_collection_protection') {
            $this->fail($command, 'immutable_collection_protection', (string) ($created->json('error.message') ?? 'A protected_handoffs collection cannot be removed or downgraded.'), false, null, $workerDetails, $artifactIdInput);
        }

        if ($versionPublish && $created->status() === 409) {
            $errorCode = $created->json('error.code');
            $details = $workerDetails + (is_array($created->json('error.details')) ? $created->json('error.details') : []);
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
                    $this->fail($command, 'invalid_request', "base_version {$baseVersion} is ahead of the live version {$liveVersion}. Read the live version with read_artifact or get_artifact, then publish with that version as base_version.", false, 'get_artifact', $workerDetails + ['artifact_id' => $artifactIdInput, 'base_version' => $baseVersion, 'live_version' => $liveVersion], $artifactIdInput);
                }
                $this->fail($command, 'stale_base', "This artifact is now at version {$liveVersion}, but your change was built on version {$baseVersion}. Read the live source with read_artifact and format source, or make your change with edit_artifact, using base_version {$liveVersion}. Never publish the plain text read_artifact returns by default: it has lost its formatting.", false, 'read_artifact', $workerDetails + [
                    'artifact_id' => $artifactIdInput,
                    'base_version' => $baseVersion,
                    'live_version' => $liveVersion,
                    'current_version' => $liveVersion,
                ], $artifactIdInput);
            }
            if (($details['reason'] ?? null) === 'public_overwrite_requires_confirmation') {
                $this->fail($command, 'public_overwrite_requires_confirmation', PublishFailedException::PUBLIC_CONFIRMATION_MESSAGE, false, 'get_artifact', $details, $artifactIdInput);
            }
            $this->fail($command, 'version_conflict', 'Another version was being published at the same time. Retry the deployment.', true, null, $workerDetails, $artifactIdInput);
        }

        if (! $created->successful()) {
            if (WorkerWriteFailure::isContention($created)) {
                $this->fail($command, 'upstream_unavailable', 'The artifact service is busy. Retry shortly.', true, null, $workerDetails, $artifactIdInput);
            }
            if ($created->status() >= 500 || $created->status() === 408) {
                $this->fail($command, 'upstream_unavailable', 'The artifact service is temporarily unavailable. Check whether the publish completed before retrying.', true, $versionPublish ? 'get_artifact' : 'list_artifacts', $workerDetails, $partialId ?? $artifactIdInput);
            }

            $this->fail($command, 'deployment_rejected', 'The artifact service could not accept this deployment.', false, null, $workerDetails, $partialId);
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
     * Uploads every file the Worker reported missing, in bounded-parallel
     * chunks. Retryable contention (HTTP 503 with `retryable: true`) and
     * pooled connection failures requeue the affected files for the next
     * round. A stale-base response is preferred over every other terminal
     * failure, across the whole chunk and across rounds: when the base
     * goes stale, the first sibling to take the artifact lock cleans up
     * the pending version and the rest surface as version_conflict or
     * not-found consequences, so reporting those first would send the
     * caller to retry a publish that can never succeed on that base.
     * Terminal failures are therefore recorded but not acted on until no
     * retryable uploads remain that could reveal a stale_base. Every
     * request, chunk and retry draws on the one publish budget (see
     * {@see self::publishDeadline()}): a chunk is only started while
     * budget remains, and each PUT's timeout is the time left, so a hung
     * PUT still ends in the structured error and no in-flight request can
     * outrun Octane's limit. PUTs are content-addressed and the Worker
     * upload is idempotent (a completed pending upload answers 204, an
     * in-flight one upserts its version_files row), so retrying a whole
     * chunk is safe.
     *
     * @param  list<array{hash: string, url: string, file: array{path: string, bytes: string, content_type: string, sha256: string}}>  $pendingUploads
     *
     * @throws PublishFailedException
     */
    private function uploadMissingFiles(array $pendingUploads, ArtifactPublish $command, string $token, string $createdId, int $createdVersion, string $referenceId, int $deadline): ?int
    {
        $handoffVersion = null;
        $attempts = 0;
        $firstTerminalResponse = null;
        $connectionFailed = false;

        while ($pendingUploads !== []) {
            $attempts++;
            $retryUploads = [];

            foreach (array_chunk($pendingUploads, self::UPLOAD_CONCURRENCY) as $chunk) {
                $remaining = $this->remainingSeconds($deadline);
                if ($remaining <= 0.05) {
                    $connectionFailed = true;
                    $retryUploads = [];

                    break;
                }

                try {
                    $responses = Http::pool(function (Pool $pool) use ($chunk, $token, $remaining, $referenceId): void {
                        foreach ($chunk as $index => $upload) {
                            $pool->as((string) $index)
                                ->withToken($token)
                                ->withHeaders(['X-Artfct-Reference-Id' => $referenceId])
                                ->timeout($remaining)
                                ->connectTimeout(min(5.0, $remaining))
                                ->withBody($upload['file']['bytes'], $upload['file']['content_type'])
                                ->put($upload['url']);
                        }
                    });
                } catch (ConnectionException) {
                    if ($attempts < self::UPLOAD_MAX_ATTEMPTS) {
                        $retryUploads = [...$retryUploads, ...$chunk];

                        continue;
                    }

                    $connectionFailed = true;

                    continue;
                }

                foreach ($chunk as $index => $upload) {
                    $response = $responses[$index] ?? null;

                    if (! $response instanceof Response) {
                        // Pooled connection failures resolve as values in
                        // the results, not as thrown exceptions.
                        if ($attempts < self::UPLOAD_MAX_ATTEMPTS) {
                            $retryUploads[] = $upload;

                            continue;
                        }

                        $connectionFailed = true;

                        continue;
                    }

                    if ($response->successful()) {
                        $version = $response->header('X-Artfct-Handoff-Version') ?: $response->json('handoff_version');
                        if (is_numeric($version)) {
                            $handoffVersion = (int) $version;
                        }

                        continue;
                    }

                    if ($attempts < self::UPLOAD_MAX_ATTEMPTS && $this->isRetryableUploadContention($response)) {
                        $retryUploads[] = $upload;

                        continue;
                    }

                    if ($this->isDefinitiveWriteRefusal($response)) {
                        $this->failUploadTerminalResponse($response, $command, $createdId, $createdVersion, $referenceId);
                    }

                    $firstTerminalResponse ??= $response;
                }
            }

            $pendingUploads = $retryUploads;

            if ($pendingUploads !== []) {
                $backoffUs = min(100_000 * 2 ** ($attempts - 1), 1_000_000);
                $roomUs = (int) (($this->remainingSeconds($deadline) - 0.05) * 1_000_000);
                if ($roomUs > 0) {
                    usleep((int) min($backoffUs, $roomUs));
                }
            }
        }

        if ($firstTerminalResponse !== null) {
            $this->failUploadTerminalResponse($firstTerminalResponse, $command, $createdId, $createdVersion, $referenceId);
        }

        if ($connectionFailed) {
            $details = WorkerWriteFailure::details($referenceId, 'upload') + ['version' => $createdVersion, 'artifact_id' => $createdId];
            WorkerWriteFailure::log($details);
            $this->fail($command, 'upstream_unavailable', 'The artifact service is temporarily unavailable. Check the live artifact before retrying.', true, 'get_artifact', $details, $createdId);
        }

        return $handoffVersion;
    }

    /**
     * The one deadline every Worker call in this publish draws on,
     * measured from `publish()` entry (the Worker phase of the request):
     * Octane's `max_execution_time` minus the margin reserved for the
     * accounting writes and response rendering after the last Worker
     * call. Per-request timeouts are set to the time remaining, so the
     * worst case ends at this deadline, inside Octane's limit.
     */
    private function publishDeadline(): int
    {
        $limitSeconds = (float) (config('octane.max_execution_time') ?: 30);
        $budgetSeconds = max(1.0, $limitSeconds - self::PUBLISH_BUDGET_MARGIN_SECONDS);

        return hrtime(true) + (int) ($budgetSeconds * 1_000_000_000);
    }

    private function remainingSeconds(int $deadline): float
    {
        return ($deadline - hrtime(true)) / 1_000_000_000;
    }

    /** Prioritize the actual refusal over sibling PUTs observing the discarded version. */
    private function isDefinitiveWriteRefusal(Response $response): bool
    {
        return $response->status() === 409
            && ($response->json('error.code') === 'stale_base'
                || $response->json('error.details.reason') === 'public_overwrite_requires_confirmation');
    }

    /**
     * @throws PublishFailedException
     */
    private function failUploadTerminalResponse(Response $response, ArtifactPublish $command, string $createdId, int $createdVersion, string $referenceId): never
    {
        // Every terminal refusal keeps the bounded diagnostics, including
        // specialized public/stale/fencing errors. The version is reserved,
        // not necessarily live; never log the underlying response details.
        $diagnostics = WorkerWriteFailure::details($referenceId, 'upload', $response) + ['artifact_id' => $createdId, 'version' => $createdVersion];
        WorkerWriteFailure::log($diagnostics);

        $code = $response->json('error.code');
        if ($command->artifactId !== null && in_array($code, ['actor_id_required', 'idempotency_conflict', 'claim_fenced'], true)) {
            $this->fail($command, $code, (string) ($response->json('error.message') ?? 'Handoff write rejected.'), false, null, $diagnostics + (array) $response->json('error.details', []), $command->artifactId);
        }
        if ($command->artifactId !== null && $response->status() === 409) {
            $errorCode = $response->json('error.code');
            $details = is_array($response->json('error.details')) ? $response->json('error.details') : [];
            if (($details['reason'] ?? null) === 'public_overwrite_requires_confirmation') {
                $this->fail($command, 'public_overwrite_requires_confirmation', PublishFailedException::PUBLIC_CONFIRMATION_MESSAGE, false, 'get_artifact', $diagnostics + $details, $command->artifactId);
            }
            if ($errorCode === 'stale_base') {
                $liveVersion = (int) ($details['live_version'] ?? 0);
                if ($command->baseVersion !== null) {
                    $this->fail($command, 'stale_base', "This artifact is now at version {$liveVersion}, but your change was built on version {$command->baseVersion}. Read the live source with read_artifact and format source, or make your change with edit_artifact, using base_version {$liveVersion}. Never publish the plain text read_artifact returns by default: it has lost its formatting.", false, 'read_artifact', $diagnostics + [
                        'artifact_id' => $command->artifactId,
                        'base_version' => $command->baseVersion,
                        'live_version' => $liveVersion,
                        'current_version' => $liveVersion,
                    ], $command->artifactId);
                }

                $this->fail($command, 'version_conflict', 'Another version was published while preparing this patch. Retry from the latest version.', true, null, $diagnostics, $command->artifactId);
            }

            $this->fail($command, 'version_conflict', 'Another version was being published at the same time. Retry the deployment.', true, null, $diagnostics, $command->artifactId);
        }

        // Preserve the existing upload refusal code for clients that consume
        // it, but no longer recommend retrying deterministic 4xx refusals.
        // A lost response or 5xx may already have committed the file/version.
        $retryable = $response->status() >= 500 || in_array($response->status(), [408, 429], true);
        $this->fail($command, 'deployment_rejected', 'The artifact service could not store the artifact content. Check the live artifact before retrying.', $retryable, 'get_artifact', $diagnostics, $createdId);
    }

    /** Whether a failed upload is Worker-side lock contention worth a retry. */
    private function isRetryableUploadContention(Response $response): bool
    {
        if ($response->status() !== 503) {
            return false;
        }

        $details = $response->json('error.details');

        return is_array($details) && ($details['retryable'] ?? null) === true;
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
        if ($artifactId !== null && ! isset($details['artifact_id'])) {
            $details['artifact_id'] = $artifactId;
        }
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
