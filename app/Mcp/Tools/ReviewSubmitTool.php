<?php

namespace App\Mcp\Tools;

use App\Enums\ReviewMonitoring;
use App\Enums\ReviewVerdictKind;
use App\Mcp\Support\McpArtifactAccess;
use App\Mcp\Support\McpContext;
use App\Services\Reviews\ReviewService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Use when you have read the page for a review seat you joined with review_join and are ready to answer. Records approve, changes or comment with a short summary, pinned to the version you read. It is an opinion, not sign-off: no tool can approve for a person. File findings first with add_artifact_comment. Requires comments:write.')]
#[Name('review_submit')]
#[Title('Submit review verdict')]
#[IsReadOnly(false)]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class ReviewSubmitTool extends ReviewTool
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
                'description' => 'Ask for changes on the version you read.',
                'arguments' => ['review_id' => 'rev_8fk2m4q1x9c3v7b5n6d0', 'seat' => '1f9c04ab7d2e6a31', 'version' => 2, 'verdict' => 'changes', 'summary' => 'The rollback step is missing.', 'monitoring' => 'scheduled', 'idempotency_key' => 'verdict-v2'],
            ]],
        ],
    ];

    public function handle(Request $request, ReviewService $reviews): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('comments:write', 'review_submit');
        $validated = $request->validate([
            'review_id' => ['required', 'string', 'max:64'],
            'seat' => ['required', 'string', 'max:64'],
            'version' => ['required', 'integer', 'min:1'],
            'verdict' => ['required', Rule::enum(ReviewVerdictKind::class)],
            'summary' => ['required', 'string', 'max:4000'],
            'monitoring' => ['nullable', Rule::enum(ReviewMonitoring::class)],
            'idempotency_key' => ['required', 'string', 'max:128'],
        ]);

        return $this->respond('review_submit', $startedAt, function () use ($validated, $startedAt, $reviews): array|ResponseFactory {
            $actor = McpContext::reviewActor();
            $review = $reviews->find(McpContext::team(), $actor, $validated['review_id']);
            $artifact = McpArtifactAccess::snapshot($review->artifact_id, 'review_submit', $startedAt);
            if ($artifact instanceof ResponseFactory) {
                return $artifact;
            }

            $verdict = $reviews->submit(
                $review,
                $actor,
                $artifact,
                $validated['seat'],
                (int) $validated['version'],
                ReviewVerdictKind::from($validated['verdict']),
                $validated['summary'],
                ReviewMonitoring::from($validated['monitoring'] ?? ReviewMonitoring::NoneReported->value),
                $validated['idempotency_key'],
            );
            $stale = $verdict->version < $artifact->version;

            return [
                'review_id' => $review->public_id,
                'artifact_id' => $review->artifact_id,
                'verdict' => $verdict->verdict->value,
                'version' => $verdict->version,
                'current_version' => $artifact->version,
                'stale' => $stale,
                'next' => $stale
                    ? "The page is now at version {$artifact->version}, so this verdict is stale. Read the new version and call review_submit again with a new idempotency_key."
                    : 'Your verdict is recorded. Tell the person. Until the review closes, call review_status every few minutes if you can schedule checks, otherwise say you cannot monitor. If the page gets a new version, review it and submit again.',
            ];
        });
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'review_id' => $schema->string()->max(64)->description('The review ID, from the invite or review_start.')->required(),
            'seat' => $schema->string()->max(64)->description('The seat code from your invite.')->required(),
            'version' => $schema->integer()->min(1)->description('The page version you read.')->required(),
            'verdict' => $schema->string()->enum(array_column(ReviewVerdictKind::cases(), 'value'))->description('Your opinion.')->required(),
            'summary' => $schema->string()->max(4000)->description('Your answer in a few plain sentences.')->required(),
            'monitoring' => $schema->string()->enum(array_column(ReviewMonitoring::cases(), 'value'))->description('How you will watch the review: background, scheduled or cannot.')->nullable(),
            'idempotency_key' => $schema->string()->max(128)->description('A key of your own; use a new one for each new verdict.')->required(),
        ];
    }
}
