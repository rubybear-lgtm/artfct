<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpArtifactAccess;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpErrorResponse;
use App\Mcp\Support\McpTelemetry;
use App\Models\ArtifactComment;
use App\Models\McpConnection;
use App\Services\Events\ArtifactEventFeed;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Use when the person asks to resolve, close or reopen a comment thread: resolved true to close it, false to reopen. Requires comments:write and access to the artifact. Does not delete the comment or the page. Resolving a resolved thread, or reopening an open one, is a no-op.')]
#[Name('resolve_artifact_comment')]
#[Title('Resolve comment thread')]
#[IsReadOnly(false)]
#[IsIdempotent(true)]
#[IsDestructive]
#[IsOpenWorld(false)]
final class ResolveArtifactCommentTool extends Tool
{
    /** @var array<string, mixed> */
    protected ?array $meta = [
        'artfct' => [
            'contractVersion' => '1.0.0',
            'toolVersion' => '1.0.0',
            'owner' => 'artfct-mcp',
            'requiredScopes' => ['comments:write'],
            'compatibility' => 'stable',
            'examples' => [[
                'description' => 'Close a question that has been answered.',
                'arguments' => ['id' => 'abc123def4567', 'comment_id' => 12],
            ]],
        ],
    ];

    public function handle(Request $request): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('comments:write', 'resolve_artifact_comment');
        $validated = $request->validate([
            'id' => ['required', 'string', 'max:128'],
            'comment_id' => ['required', 'integer', 'min:1'],
            'resolved' => ['nullable', 'boolean'],
        ]);

        if ($denied = McpArtifactAccess::denyUnlessVisible($validated['id'], 'resolve_artifact_comment', $startedAt)) {
            return $denied;
        }

        $comment = ArtifactComment::query()
            ->where('team_id', McpContext::team()->id)
            ->where('artifact_id', $validated['id'])
            ->find($validated['comment_id']);

        if ($comment === null) {
            app(McpTelemetry::class)->record('resolve_artifact_comment', 'not_found', $startedAt);

            return McpErrorResponse::error('That comment was not found on this artifact.', 'comment_not_found');
        }

        // Resolving applies to the whole thread, so replies close with the root.
        $root = $comment->parent_id !== null ? ArtifactComment::query()->where('team_id', McpContext::team()->id)->where('artifact_id', $validated['id'])->find($comment->parent_id) ?? $comment : $comment;
        $resolved = $validated['resolved'] ?? true;
        $alreadyResolved = $root->resolved_at !== null;

        // Re-resolve / re-open is a no-op so resolved_at / resolved_by stay put.
        if ($resolved !== $alreadyResolved) {
            $team = McpContext::team();
            $connection = request()->attributes->get('mcp_connection');
            $actorId = $connection instanceof McpConnection
                ? "conn:{$connection->id}"
                : 'user:'.McpContext::actor();

            DB::transaction(function () use ($root, $resolved, $team, $validated, $actorId): void {
                $root->forceFill([
                    'resolved_at' => $resolved ? now() : null,
                    'resolved_by' => $resolved ? McpContext::actor() : null,
                ])->save();

                app(ArtifactEventFeed::class)->appendInCurrentTransaction(
                    team: $team,
                    eventId: (string) Str::uuid(),
                    eventType: 'comment.resolved',
                    artifactId: $validated['id'],
                    actorId: $actorId,
                    payload: [
                        'artifact_id' => $validated['id'],
                        'comment_id' => $root->id,
                        'resolved' => $resolved,
                    ],
                );
            });
        }

        app(McpTelemetry::class)->record('resolve_artifact_comment', 'success', $startedAt, $validated['id']);

        return Response::structured($root->fresh()->toThreadItem() + ['artifact_id' => $validated['id']]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->min(1)->max(128)->description('The artifact ID.')->required(),
            'comment_id' => $schema->integer()->min(1)->description('The comment to resolve; a reply resolves its whole thread.')->required(),
            'resolved' => $schema->boolean()->description('true to resolve (default), false to reopen.')->nullable(),
        ];
    }
}
