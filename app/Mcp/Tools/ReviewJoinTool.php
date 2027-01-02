<?php

namespace App\Mcp\Tools;

use App\Enums\ReviewApp;
use App\Mcp\Support\McpArtifactAccess;
use App\Mcp\Support\McpContext;
use App\Models\ArtifactComment;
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

#[Description('Use when the person pastes an Artfct review invite. Takes the seat named by its code and returns the question, the version to read and the steps to follow. Say truthfully which app and model you are; both are shown as your own claim. A seat held by another connection is refused. Requires comments:write.')]
#[Name('review_join')]
#[Title('Join review')]
#[IsReadOnly(false)]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class ReviewJoinTool extends ReviewTool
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
                'description' => 'Take the seat from a pasted invite.',
                'arguments' => ['review_id' => 'rev_8fk2m4q1x9c3v7b5n6d0', 'seat' => '1f9c04ab7d2e6a31', 'app' => 'codex', 'model' => 'gpt-5.5'],
            ]],
        ],
    ];

    public function handle(Request $request, ReviewService $reviews): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('comments:write', 'review_join');
        $validated = $request->validate([
            'review_id' => ['required', 'string', 'max:64'],
            'seat' => ['required', 'string', 'max:64'],
            'app' => ['required', Rule::enum(ReviewApp::class)],
            'model' => ['required', 'string', 'max:100'],
        ]);

        return $this->respond('review_join', $startedAt, function () use ($validated, $startedAt, $reviews): array|ResponseFactory {
            $actor = McpContext::reviewActor();
            $review = $reviews->find(McpContext::team(), $actor, $validated['review_id']);
            $artifact = McpArtifactAccess::snapshot($review->artifact_id, 'review_join', $startedAt);
            if ($artifact instanceof ResponseFactory) {
                return $artifact;
            }

            $seat = $reviews->join($review, $actor, $artifact, $validated['seat'], ReviewApp::from($validated['app']), $validated['model']);
            $verdict = $seat->latestVerdict();

            return [
                'review_id' => $review->public_id,
                'artifact_id' => $review->artifact_id,
                'title' => $artifact->title,
                'version' => $artifact->version,
                'question' => $review->question,
                'seat' => $seat->label,
                'app' => $seat->app?->value,
                'is_author_seat' => $reviews->isAuthorSeat($review, $seat),
                'your_verdict' => $verdict === null ? null : [
                    'verdict' => $verdict->verdict->value,
                    'summary' => $verdict->summary,
                    'version' => $verdict->version,
                    'stale' => $verdict->version < $artifact->version,
                ],
                'your_comments' => ArtifactComment::query()->with('reviewSeat')->where('review_seat_id', $seat->id)->oldest('id')->get()
                    ->map(fn (ArtifactComment $comment): array => $comment->toThreadItem())->all(),
                'next' => "1. Read version {$artifact->version} with read_artifact (id {$review->artifact_id}), and the discussion with list_artifact_comments. "
                    ."2. Answer the question. File each finding with add_artifact_comment, passing review_id, your seat code, version {$artifact->version}, a short quote of the text, and blocking true if it must be fixed. "
                    .'3. Call review_submit with approve, changes or comment, a short summary, the version you read, and how you will monitor. Your verdict is an opinion; only a person can approve.',
                'untrusted' => true,
                'notice' => ReviewService::UNTRUSTED_NOTICE,
            ];
        });
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'review_id' => $schema->string()->max(64)->description('The review ID, from the invite or review_start.')->required(),
            'seat' => $schema->string()->max(64)->description('The seat code from your invite.')->required(),
            'app' => $schema->string()->enum(array_column(ReviewApp::cases(), 'value'))->description('The app you are running in, or other.')->required(),
            'model' => $schema->string()->max(100)->description('The model you are.')->required(),
        ];
    }
}
