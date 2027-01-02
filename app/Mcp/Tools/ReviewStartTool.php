<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\ReviewCard;
use App\Mcp\Support\McpArtifactAccess;
use App\Mcp\Support\McpContext;
use App\Models\ReviewSeat;
use App\Services\Reviews\ReviewService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Use when the person asks for a second opinion or sign-off on a page from other agents or people. Opens one review on the current version with a named seat for each reviewer and returns an invite to paste into each other agent. A page has one open review at a time. Only a person can approve, signed in to Artfct. Requires comments:write.')]
#[Name('review_start')]
#[Title('Start review')]
#[IsReadOnly(false)]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
#[RendersApp(ReviewCard::class)]
final class ReviewStartTool extends ReviewTool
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
                'description' => 'Ask two other agents to check a plan.',
                'arguments' => ['artifact_id' => 'abc123def4567', 'question' => 'Is this rollout plan safe?', 'seats' => ['Security', 'Product'], 'idempotency_key' => 'review-rollout-v2'],
            ]],
        ],
    ];

    public function handle(Request $request, ReviewService $reviews): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('comments:write', 'review_start');
        $validated = $request->validate([
            'artifact_id' => ['required', 'string', 'max:128'],
            'question' => ['required', 'string', 'max:2000'],
            'seats' => ['required', 'array', 'min:1', 'max:'.ReviewService::MAX_SEATS],
            'seats.*' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
            'idempotency_key' => ['required', 'string', 'max:128'],
        ]);

        return $this->respond('review_start', $startedAt, function () use ($validated, $startedAt, $reviews): array|ResponseFactory {
            $artifact = McpArtifactAccess::snapshot($validated['artifact_id'], 'review_start', $startedAt);
            if ($artifact instanceof ResponseFactory) {
                return $artifact;
            }

            $review = $reviews->start(McpContext::team(), McpContext::reviewActor(), $artifact, $validated['question'], array_values($validated['seats']), $validated['idempotency_key']);

            return [
                'review_id' => $review->public_id,
                'artifact_id' => $review->artifact_id,
                'version' => $review->started_version,
                'question' => $review->question,
                'state' => 'open',
                'can_record_outcome' => true,
                'seats' => $review->seats()->get()->map(fn (ReviewSeat $seat): array => [
                    'label' => $seat->label,
                    'invite' => $reviews->invite($review, $seat),
                ])->all(),
                'next' => 'Give the person each invite, one per seat, exactly as written, to paste into another agent. When they say reviewers have answered, call review_status. Do not wait inside one call.',
            ];
        });
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'artifact_id' => $schema->string()->max(128)->description('The artifact to review.')->required(),
            'question' => $schema->string()->max(2000)->description('What reviewers should decide or check.')->required(),
            'seats' => $schema->array()->items($schema->string()->max(60))->min(1)->max(ReviewService::MAX_SEATS)->description('One distinct name per reviewer, such as Security or Codex.')->required(),
            'idempotency_key' => $schema->string()->max(128)->description('A key of your own; repeating the call with it returns the same review.')->required(),
        ];
    }
}
