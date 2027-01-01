<?php

namespace App\Mcp\Tools;

use App\Enums\ReviewOutcome;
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

#[Description('Use when the person has decided how a review they started ended. Records proceed, revise or dropped with a closing note saying what was decided and what is still open, and stops new verdicts. Draft the note and confirm it with the person first. Closing is final and is not approval. Call review_status before it. Requires comments:write.')]
#[Name('review_close')]
#[Title('Close review')]
#[IsReadOnly(false)]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class ReviewCloseTool extends ReviewTool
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
                'description' => 'Record what the person decided.',
                'arguments' => ['review_id' => 'rev_8fk2m4q1x9c3v7b5n6d0', 'outcome' => 'revise', 'closing_note' => 'Add a rollback step before shipping. Pricing is still open.'],
            ]],
        ],
    ];

    public function handle(Request $request, ReviewService $reviews): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('comments:write', 'review_close');
        $validated = $request->validate([
            'review_id' => ['required', 'string', 'max:64'],
            'outcome' => ['required', Rule::enum(ReviewOutcome::class)],
            'closing_note' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->respond('review_close', $startedAt, function () use ($validated, $startedAt, $reviews): array|ResponseFactory {
            $actor = McpContext::reviewActor();
            $review = $reviews->find(McpContext::team(), $actor, $validated['review_id']);
            $artifact = McpArtifactAccess::snapshot($review->artifact_id, 'review_close', $startedAt);
            if ($artifact instanceof ResponseFactory) {
                return $artifact;
            }

            $review = $reviews->close($review, $actor, $artifact, ReviewOutcome::from($validated['outcome']), $validated['closing_note'] ?? null);

            return $reviews->status($review, $actor, $artifact);
        });
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'review_id' => $schema->string()->max(64)->description('The review ID, from the invite or review_start.')->required(),
            'outcome' => $schema->string()->enum(array_column(ReviewOutcome::cases(), 'value'))->description('proceed, revise or dropped.')->required(),
            'closing_note' => $schema->string()->max(2000)->description('What was decided and what is still open.')->nullable(),
        ];
    }
}
