<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\ArtifactCard;
use App\Mcp\Support\ArtifactContentWarnings;
use App\Mcp\Support\McpArtifactLink;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpErrorResponse;
use App\Mcp\Support\McpTelemetry;
use App\Mcp\Support\PublishProvenance;
use App\Services\Artifacts\ArtifactEditor;
use App\Services\Artifacts\ArtifactIdShape;
use App\Services\Artifacts\PublishFailedException;
use App\Services\FeatureFlags;
use App\Support\ClientIp;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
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

#[Description('Use when the person asks to change, add to, fix or remove part of a page that is already published. get_guidance (topic collaborate) documents the formats and limits. Replaces exact text in one file and publishes a new version under the same link, so you do not resend the page and everything else keeps its formatting. First call read_artifact with format source, then copy old_text exactly from it and pass the version you read as base_version. Each old_text must occur exactly once. To insert, use a nearby line as old_text and repeat it in new_text with your addition. All edits apply or nothing is published: a changed page returns stale_base, missing text returns edit_no_match, and repeated text returns edit_ambiguous_match. When editing a live public artifact, also pass expected_sharing: "public" (and optionally expected_title) to confirm the public edit. Title, description and sharing are kept. To replace the whole page or a binary file, use deploy_artifact; for rows in a page\'s database, use db_update.')]
#[Name('edit_artifact')]
#[Title('Edit artifact')]
#[IsReadOnly(false)]
#[IsIdempotent(true)]
#[IsDestructive]
#[IsOpenWorld(true)]
#[RendersApp(ArtifactCard::class)]
final class EditArtifactTool extends Tool
{
    private const MAX_EDITS = 100;

    /** @var array<string, mixed> */
    protected ?array $meta = [
        'artfct' => [
            'contractVersion' => '1.0.0',
            'guidanceVersion' => '1.23.0',
            'toolVersion' => '1.0.0',
            'owner' => 'artfct-mcp',
            'requiredScopes' => ['artifacts:deploy'],
            'compatibility' => 'stable',
            'examples' => [[
                'description' => 'Add one line to a Markdown page, keeping every other byte.',
                'arguments' => [
                    'artifact_id' => 'abc123def4567',
                    'base_version' => 4,
                    'edits' => [['old_text' => "## Changes\n", 'new_text' => "## Changes\n\n- Added `pest_browser`\n"]],
                ],
            ]],
        ],
    ];

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, ArtifactEditor $editor, McpTelemetry $telemetry): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('artifacts:deploy', 'edit_artifact');
        // `present`, not `required`: whitespace is a legitimate match and an
        // empty new_text deletes, and `required` refuses both.
        $validated = $request->validate([
            'artifact_id' => ['required', 'string', 'max:128'],
            'base_version' => ['required', 'integer', 'min:1'],
            'path' => ['nullable', 'string', 'max:255'],
            'edits' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_EDITS],
            'edits.*' => ['array'],
            'edits.*.old_text' => ['present', 'string'],
            'edits.*.new_text' => ['present', 'string'],
            'model' => ['nullable', 'string', 'max:100'],
            'expected_sharing' => ['nullable', 'string', 'in:private,team,public'],
            'expected_title' => ['nullable', 'string', 'max:200'],
            'handoff_fence' => ['nullable', 'array'],
            'handoff_fence.board_id' => ['required_with:handoff_fence', 'string', 'max:128'],
            'handoff_fence.doc_id' => ['required_with:handoff_fence', 'string', 'max:128'],
            'handoff_fence.claim_id' => ['required_with:handoff_fence', 'string', 'max:128'],
            'handoff_fence.idempotency_key' => ['required_with:handoff_fence', 'string', 'min:1', 'max:128'],
        ]);

        $artifactId = $validated['artifact_id'];
        if (! ArtifactIdShape::isPermanent($artifactId)) {
            return McpErrorResponse::error('`artifact_id` must be the permanent artifact id deploy_artifact returned: 13 lowercase base36 characters or 32 hexadecimal characters.', 'invalid_request');
        }

        foreach ($validated['edits'] as $index => $edit) {
            if ($edit['old_text'] === '') {
                return McpErrorResponse::error("edits[{$index}]: old_text must not be empty. To insert text, use a nearby line as old_text and repeat it in new_text with your addition.", 'invalid_request', details: ['edit_index' => $index]);
            }
        }

        $team = McpContext::team();
        $strictWriteGuards = app(FeatureFlags::class)->enabled('strict-write-guards', $team);
        $httpRequest = McpContext::httpRequest();
        $clientName = $httpRequest->header('MCP-Client-Name');

        try {
            $edited = $editor->edit(
                team: $team,
                actor: McpContext::actor(),
                credentialToken: (string) $httpRequest->bearerToken(),
                artifactId: $artifactId,
                baseVersion: (int) $validated['base_version'],
                path: $validated['path'] ?? null,
                edits: array_map(
                    static fn (array $edit): array => ['old_text' => $edit['old_text'], 'new_text' => $edit['new_text']],
                    $validated['edits'],
                ),
                provenance: PublishProvenance::for('edit_artifact', $validated['model'] ?? null),
                ip: ClientIp::for($httpRequest),
                userAgent: $httpRequest->userAgent() ?? 'unknown',
                clientName: is_string($clientName) && trim($clientName) !== '' ? trim($clientName) : null,
                expectedSharing: $validated['expected_sharing'] ?? null,
                expectedTitle: $validated['expected_title'] ?? null,
                requirePublicConfirmation: $strictWriteGuards,
                handoffFence: isset($validated['handoff_fence']) ? [
                    'board_id' => (string) $validated['handoff_fence']['board_id'],
                    'doc_id' => (string) $validated['handoff_fence']['doc_id'],
                    'claim_id' => (string) $validated['handoff_fence']['claim_id'],
                    'idempotency_key' => (string) $validated['handoff_fence']['idempotency_key'],
                ] : null,
            );
        } catch (PublishFailedException $exception) {
            $telemetry->record('edit_artifact', $exception->errorCode, $startedAt, $exception->artifactId);

            return McpErrorResponse::error(
                $exception->getMessage(),
                $exception->errorCode,
                $exception->retryable,
                $exception->nextAction,
                $exception->details,
            );
        }

        $telemetry->record('edit_artifact', 'success', $startedAt, $artifactId);

        $link = McpArtifactLink::forArtifact($team->slug, $artifactId, $edited['tier']);
        if ($link instanceof ResponseFactory) {
            return $link;
        }

        $result = [
            'id' => $artifactId,
            'artifact_type' => $edited['artifact_type'],
            'view_url' => $link,
            'sharing' => $edited['sharing'],
            'version' => $edited['version'],
            'base_version' => (int) $validated['base_version'],
            'changed' => $edited['changed'],
            'path' => $edited['path'],
            'title' => $edited['title'],
            'organization' => $team->slug,
            'organization_name' => $team->name,
        ];

        if (($edited['handoff_version'] ?? null) !== null) {
            $result['handoff_version'] = $edited['handoff_version'];
        }

        $warnings = ArtifactContentWarnings::for([[
            'path' => $edited['path'],
            'bytes' => $edited['content'],
            'content_type' => $edited['content_type'],
        ]]);
        if ($warnings !== []) {
            $result['warnings'] = $warnings;
        }

        return Response::structured($result);
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'artifact_id' => $schema->string()->min(1)->max(128)->description('The id of the artifact to edit.')->required(),
            'base_version' => $schema->integer()->min(1)->description('The version you read the source from. If the artifact has moved on, nothing is published and stale_base returns live_version.')->required(),
            'path' => $schema->string()->max(255)->description('The file to edit, as listed in files by read_artifact with format source. Defaults to the entrypoint.')->nullable(),
            'edits' => $schema->array()->items($schema->object([
                'old_text' => $schema->string()->min(1)->description('Exact text to replace, copied from the source with its whitespace and line breaks. Must occur exactly once in the file.')->required(),
                'new_text' => $schema->string()->description('The text to put in its place. Empty deletes old_text.')->required(),
            ]))->min(1)->max(self::MAX_EDITS)->description('Replacements, applied in order: each one sees the text the previous one left. All apply or none do.')->required(),
            'model' => $schema->string()->max(100)->description('Optional model name for provenance.')->nullable(),
            'expected_sharing' => $schema->string()->enum(['private', 'team', 'public'])->description('Pass `"public"` to confirm editing a live `public` artifact (required when strict write guards are enabled).')->nullable(),
            'expected_title' => $schema->string()->max(200)->description('Optional with `expected_sharing: "public"`: confirms the live public artifact title matches before editing.')->nullable(),
            'handoff_fence' => $schema->object([
                'board_id' => $schema->string()->required(),
                'doc_id' => $schema->string()->required(),
                'claim_id' => $schema->string()->required(),
                'idempotency_key' => $schema->string()->required(),
            ])->description('Optional atomic handoff claim fence. Verifies your active claim and records result_version in the same transaction.')->nullable(),
        ];
    }
}
