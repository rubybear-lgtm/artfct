<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpArtifactAccess;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpErrorResponse;
use App\Mcp\Support\McpTelemetry;
use App\Models\ArtifactComment;
use App\Models\McpConnection;
use App\Models\User;
use App\Services\Events\ArtifactEventFeed;
use App\Services\Reviews\ReviewException;
use App\Services\Reviews\ReviewService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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

#[Description('Use when the person asks you to comment on, leave feedback on or reply to a note on a page. Call list_artifact_comments first. Pass parent_id only to reply; a reply to a reply attaches to the root thread. Requires comments:write. A review seat also passes review_id, seat, the version it read, blocking true for a finding that must be fixed, and a short quote of the text it is about. Plain text only, up to 4000 characters. API reference: https://artfct.dev/docs.')]
#[Name('add_artifact_comment')]
#[Title('Comment on artifact')]
#[IsReadOnly(false)]
#[IsIdempotent(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class AddArtifactCommentTool extends Tool
{
    /** Comments one member (or the tool acting for them) may add per minute. */
    private const PER_MINUTE = 30;

    /** @var array<string, mixed> */
    protected ?array $meta = [
        'artfct' => [
            'contractVersion' => '1.0.0',
            'toolVersion' => '1.1.0',
            'owner' => 'artfct-mcp',
            'requiredScopes' => ['comments:write'],
            'compatibility' => 'stable',
            'examples' => [[
                'description' => 'Ask a question on a shared report.',
                'arguments' => ['id' => 'abc123def4567', 'body' => 'Does this include the October refunds?'],
            ]],
        ],
    ];

    public function handle(Request $request, ReviewService $reviews): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('comments:write', 'add_artifact_comment');
        $validated = $request->validate([
            'id' => ['required', 'string', 'max:128'],
            'body' => ['required', 'string', 'min:1', 'max:'.ArtifactComment::MAX_BODY_LENGTH],
            'parent_id' => ['nullable', 'integer', 'min:1'],
            'review_id' => ['nullable', 'string', 'max:64', 'required_with:seat,version,quote,quote_prefix,quote_suffix,blocking'],
            'seat' => ['nullable', 'string', 'max:64', 'required_with:review_id'],
            'version' => ['nullable', 'integer', 'min:1', 'required_with:review_id'],
            'blocking' => ['nullable', 'boolean'],
            'quote' => ['nullable', 'string', 'min:1', 'max:1000'],
            'quote_prefix' => ['nullable', 'string', 'max:200'],
            'quote_suffix' => ['nullable', 'string', 'max:200'],
        ]);

        $artifact = McpArtifactAccess::snapshot($validated['id'], 'add_artifact_comment', $startedAt);
        if ($artifact instanceof ResponseFactory) {
            return $artifact;
        }

        $team = McpContext::team();
        $key = 'artifact-comment:'.$team->id.':'.McpContext::actor();
        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            app(McpTelemetry::class)->record('add_artifact_comment', 'rate_limited', $startedAt);

            return McpErrorResponse::error('You are commenting too quickly. Retry shortly.', 'rate_limited', true);
        }

        $parentId = $validated['parent_id'] ?? null;
        $threadRoot = null;
        if ($parentId !== null) {
            $parent = ArtifactComment::query()
                ->where('team_id', $team->id)
                ->where('artifact_id', $validated['id'])
                ->find($parentId);

            if ($parent === null) {
                return McpErrorResponse::error('That comment was not found on this artifact.', 'comment_not_found');
            }

            // Threads are one level deep: a reply to a reply joins the root thread.
            if ($parent->parent_id !== null) {
                $threadRoot = ArtifactComment::query()
                    ->where('team_id', $team->id)
                    ->where('artifact_id', $validated['id'])
                    ->find($parent->parent_id) ?? $parent;
                $parentId = $threadRoot->id;
            } else {
                $threadRoot = $parent;
                $parentId = $parent->id;
            }
        }

        $reviewFields = [];
        if (isset($validated['review_id'])) {
            try {
                $actor = McpContext::reviewActor();
                $reviewFields = $reviews->commentFields(
                    $reviews->find($team, $actor, $validated['review_id']),
                    $actor,
                    $artifact,
                    (string) $validated['seat'],
                    (int) $validated['version'],
                    $parentId !== null,
                    (bool) ($validated['blocking'] ?? false),
                    $validated['quote'] ?? null,
                    $validated['quote_prefix'] ?? null,
                    $validated['quote_suffix'] ?? null,
                );
            } catch (ReviewException $exception) {
                app(McpTelemetry::class)->record('add_artifact_comment', $exception->errorCode, $startedAt, $validated['id']);

                return McpErrorResponse::error($exception->getMessage(), $exception->errorCode, false, null, $exception->details);
            }
        }

        RateLimiter::hit($key, 60);

        $user = User::query()->find((int) McpContext::actor());
        $connection = request()->attributes->get('mcp_connection');
        $agentName = McpContext::agentName()
            ?? ($connection instanceof McpConnection ? $connection->client_name : null);
        $actorId = $connection instanceof McpConnection
            ? "conn:{$connection->id}"
            : 'user:'.McpContext::actor();

        $comment = DB::transaction(function () use ($team, $validated, $parentId, $user, $agentName, $actorId, $reviewFields): ArtifactComment {
            $comment = ArtifactComment::query()->create([
                'team_id' => $team->id,
                'artifact_id' => $validated['id'],
                'parent_id' => $parentId,
                'author_user_id' => McpContext::actor(),
                'author_name' => McpContext::agentName() ?? $user?->name,
                'author_agent' => $agentName,
                'body' => $validated['body'],
            ] + $reviewFields);

            app(ArtifactEventFeed::class)->appendInCurrentTransaction(
                team: $team,
                eventId: (string) Str::uuid(),
                eventType: 'comment.created',
                artifactId: $validated['id'],
                actorId: $actorId,
                payload: [
                    'artifact_id' => $validated['id'],
                    'comment_id' => $comment->id,
                    'parent_id' => $comment->parent_id,
                ],
                occurredAt: $comment->created_at ?? now(),
            );

            return $comment;
        });

        app(McpTelemetry::class)->record('add_artifact_comment', 'success', $startedAt, $validated['id']);

        return Response::structured($comment->toThreadItem($threadRoot) + ['artifact_id' => $validated['id']]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->min(1)->max(128)->description('The artifact ID.')->required(),
            'body' => $schema->string()->min(1)->max(ArtifactComment::MAX_BODY_LENGTH)->description('The comment, as plain text.')->required(),
            'parent_id' => $schema->integer()->min(1)->description('The comment to reply to; omit to start a new thread. A reply to a reply is attached to the root.')->nullable(),
            'review_id' => $schema->string()->max(64)->description('Only when commenting as a review seat: the review ID.')->nullable(),
            'seat' => $schema->string()->max(64)->description('The seat code from your invite; required with review_id.')->nullable(),
            'version' => $schema->integer()->min(1)->description('The page version you read; required with review_id.')->nullable(),
            'blocking' => $schema->boolean()->description('true for a finding that should be fixed before approval. New threads only.')->nullable(),
            'quote' => $schema->string()->min(1)->max(1000)->description('The exact text on the page this is about. New threads only.')->nullable(),
            'quote_prefix' => $schema->string()->max(200)->description('A little text just before the quote.')->nullable(),
            'quote_suffix' => $schema->string()->max(200)->description('A little text just after the quote.')->nullable(),
        ];
    }
}
