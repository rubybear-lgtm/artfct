<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\ArtifactCard;
use App\Mcp\Support\McpArtifactLink;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpErrorResponse;
use App\Mcp\Support\McpTelemetry;
use App\Mcp\Support\McpTimestamp;
use App\Services\Artifacts\ArtifactIdShape;
use App\Services\Artifacts\ArtifactTypeResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Use when you need a fresh link, current version, sharing or other metadata for a known artifact id. This does not return the written content. Use read_artifact to summarize or quote the page, then cite the version. The returned view_url is where a person opens the artifact; for a secure artifact it is minted at click time.')]
#[Name('get_artifact')]
#[Title('Get artifact details')]
#[IsReadOnly]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
#[RendersApp(ArtifactCard::class)]
final class GetArtifactTool extends Tool
{
    /** @var array<string, mixed> */
    protected ?array $meta = [
        'artfct' => [
            'contractVersion' => '1.0.0',
            'toolVersion' => '1.0.0',
            'owner' => 'artfct-mcp',
            'requiredScopes' => ['artifacts:read'],
            'compatibility' => 'stable',
            'examples' => [[
                'description' => 'Read safe metadata for one artifact.',
                'arguments' => ['id' => 'abc123'],
            ]],
        ],
    ];

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('artifacts:read', 'get_artifact');
        $validated = $request->validate([
            'id' => ['required', 'string', 'max:128'],
            'version' => ['nullable', 'integer', 'min:1'],
        ]);

        if (! ArtifactIdShape::isPermanent($validated['id'])) {
            app(McpTelemetry::class)->record('get_artifact', 'invalid_request', $startedAt);

            return McpErrorResponse::error(
                'The id field must be a permanent artifact id (13 lowercase base36 or 32 hexadecimal characters).',
                'invalid_request',
            );
        }

        $version = isset($validated['version']) ? (int) $validated['version'] : null;

        $workerBaseUrl = config('services.worker.base_url');
        if (! is_string($workerBaseUrl) || $workerBaseUrl === '') {
            app(McpTelemetry::class)->record('get_artifact', 'error', $startedAt);

            return McpErrorResponse::error('The artifact service is not configured.', 'configuration_error');
        }

        $artifactUrl = rtrim($workerBaseUrl, '/').'/v1/artifacts/'.$validated['id'];

        try {
            $response = Http::withToken(McpContext::httpRequest()->bearerToken())
                ->get($artifactUrl);

            $versionResponse = $version === null
                ? null
                : Http::withToken(McpContext::httpRequest()->bearerToken())
                    ->get($artifactUrl.'/versions/'.$version);
        } catch (\Throwable $exception) {
            report($exception);
            app(McpTelemetry::class)->record('get_artifact', 'error', $startedAt);

            return McpErrorResponse::error('The artifact service is temporarily unavailable.', 'upstream_unavailable', true);
        }

        if ($response->status() === 404) {
            app(McpTelemetry::class)->record('get_artifact', 'not_found', $startedAt);

            return McpErrorResponse::error('That artifact was not found in the authenticated workspace.', 'artifact_not_found');
        }

        if (! $response->successful()) {
            app(McpTelemetry::class)->record('get_artifact', 'error', $startedAt);

            return McpErrorResponse::error('The artifact service could not retrieve that artifact.', 'artifact_retrieval_failed', true);
        }

        if ($versionResponse !== null && $versionResponse->status() === 404) {
            app(McpTelemetry::class)->record('get_artifact', 'version_not_found', $startedAt);

            return McpErrorResponse::error('That version of the artifact was not found.', 'version_not_found');
        }

        if ($versionResponse !== null && ! $versionResponse->successful()) {
            app(McpTelemetry::class)->record('get_artifact', 'error', $startedAt);

            return McpErrorResponse::error('The artifact service could not retrieve that version.', 'artifact_retrieval_failed', true);
        }

        $artifactId = (string) $response->json('id');
        $tier = $response->json('tier');
        $artifactType = app(ArtifactTypeResolver::class)->typesFor(McpContext::team(), [$artifactId])[$artifactId] ?? null;
        $access = [
            'artifact_type' => $artifactType,
            'sharing' => $this->sharingFromResponse($response->json('sharing'), is_string($tier) ? $tier : null),
            'edit_access' => $response->json('edit_access'),
            'can_edit' => $response->json('can_edit'),
            'can_change_sharing' => $response->json('can_change_sharing'),
            // Whether the artifact is owned by the MCP caller, without exposing
            // the owner's raw user id.
            'owner_is_you' => $this->ownerIsCaller($response->json('owner_user_id')),
        ];
        // The metadata endpoint returns no URL, so an anonymous artifact's link
        // is built from this environment's public base.
        $link = McpArtifactLink::forArtifact(McpContext::team()->slug, $artifactId, is_string($tier) ? $tier : null, null, $version);

        if ($link instanceof ResponseFactory) {
            app(McpTelemetry::class)->record('get_artifact', McpArtifactLink::ERROR_CODE, $startedAt, $validated['id']);

            return $link;
        }

        app(McpTelemetry::class)->record('get_artifact', 'success', $startedAt, $validated['id']);

        if ($versionResponse !== null) {
            // Prefer the named version's own timestamp, not the live artifact's.
            $versionUpdatedAt = $versionResponse->json('updated_at') ?? $versionResponse->json('created_at');

            return Response::structured([
                'id' => $artifactId,
                'view_url' => $link,
                'version' => (int) $versionResponse->json('version'),
                'version_count' => $response->json('version_count'),
                'updated_at' => McpTimestamp::format($versionUpdatedAt),
                'title' => $versionResponse->json('title'),
                'description' => $versionResponse->json('description'),
                'created_at' => McpTimestamp::format($versionResponse->json('created_at')),
                'created_by' => $versionResponse->json('created_by'),
                'agent' => $versionResponse->json('agent'),
                'current' => $versionResponse->json('current'),
                'restored_from' => $versionResponse->json('restored_from'),
                'database' => $this->databaseFromResponse($response),
            ] + $access);
        }

        $provenance = $response->json('provenance');

        return Response::structured([
            'id' => $artifactId,
            'view_url' => $link,
            'entrypoint' => $response->json('entrypoint'),
            'created_at' => McpTimestamp::format($response->json('created_at')),
            'expires_at' => McpTimestamp::format($response->json('expires_at')),
            'title' => $response->json('title'),
            'description' => $response->json('description'),
            'version' => $response->json('version'),
            'version_count' => $response->json('version_count'),
            'updated_at' => McpTimestamp::format($response->json('updated_at')),
            'agent' => is_array($provenance) ? ($provenance['agent'] ?? null) : null,
            'model' => is_array($provenance) ? ($provenance['model'] ?? null) : null,
            'database' => $this->databaseFromResponse($response),
            'provenance' => [
                'agent' => is_array($provenance) ? ($provenance['agent'] ?? null) : null,
                'repo_url' => is_array($provenance) ? ($provenance['repo_url'] ?? null) : null,
                'commit_sha' => is_array($provenance) ? ($provenance['commit_sha'] ?? null) : null,
                'model' => is_array($provenance) ? ($provenance['model'] ?? null) : null,
            ],
        ] + $access);
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()
                ->min(1)
                ->max(128)
                ->description('The artifact ID returned by deploy_artifact or search_artifacts.')
                ->required(),
            'version' => $schema->integer()->min(1)->description('Optional published version to read; omitted reads the artifact and its current version.')->nullable(),
        ];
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

    /** True only when the Worker named an owner and it is the calling credential. */
    private function ownerIsCaller(mixed $ownerUserId): bool
    {
        return is_string($ownerUserId) && $ownerUserId !== '' && $ownerUserId === McpContext::actor();
    }

    /**
     * The database manifest the Worker reported (`{collections: {...}}`),
     * or null when the artifact declares no database. Passed through
     * verbatim: the Worker owns the shape.
     *
     * @return array<string, mixed>|null
     */
    private function databaseFromResponse(mixed $response): ?array
    {
        $database = $response->json('database');

        return is_array($database) ? $database : null;
    }
}
