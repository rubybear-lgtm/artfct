<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Use when completing a claimed handoff on a protected Team Handoffs board. Requires matching claim_id, signed actor_id, if_version, active lease, and target artifact current_version == (result_version ?? target_version).')]
#[Name('handoff_complete')]
#[Title('Complete handoff')]
#[IsReadOnly(false)]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class HandoffCompleteTool extends HandoffTool
{
    /** @var array<string, mixed> */
    protected ?array $meta = [
        'artfct' => [
            'contractVersion' => '1.0.0',
            'toolVersion' => '1.0.0',
            'owner' => 'artfct-mcp',
            'requiredScopes' => ['data:write'],
            'compatibility' => 'stable',
            'examples' => [
                [
                    'description' => 'Complete a claimed handoff with an approved verdict.',
                    'arguments' => [
                        'board_id' => 'abc123def456x',
                        'doc_id' => 'handoff-1',
                        'claim_id' => 'claim-1',
                        'if_version' => 3,
                        'verdict' => 'approved',
                        'summary' => 'Reviewed and approved.',
                        'idempotency_key' => 'complete-handoff-1-v3',
                    ],
                ],
            ],
        ],
    ];

    public function handle(Request $request): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('data:write', 'handoff_complete');

        $validated = $request->validate([
            'board_id' => ['required', 'string', 'max:128'],
            'doc_id' => self::DOC_ID_RULE,
            'claim_id' => ['required', 'string', 'min:1', 'max:128'],
            'if_version' => ['required', 'integer', 'min:1'],
            'verdict' => ['required', 'string', 'in:approved,changes_requested,completed,closed'],
            'summary' => ['required', 'string', 'min:1', 'max:2000'],
            'evidence_artifact_id' => ['nullable', 'string', 'max:128'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:128'],
        ]);

        $payload = [
            'doc_id' => $validated['doc_id'],
            'claim_id' => $validated['claim_id'],
            'if_version' => (int) $validated['if_version'],
            'verdict' => $validated['verdict'],
            'summary' => $validated['summary'],
            'idempotency_key' => $validated['idempotency_key'],
        ];
        if (isset($validated['evidence_artifact_id']) && $validated['evidence_artifact_id'] !== '') {
            $payload['evidence_artifact_id'] = $validated['evidence_artifact_id'];
        }

        return $this->sendHandoff('handoff_complete', $startedAt, $validated['board_id'], 'complete', $payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'board_id' => $schema->string()->min(1)->max(128)->description('The protected handoffs board artifact ID.')->required(),
            'doc_id' => $schema->string()->min(1)->max(128)->description('Handoff document ID.')->required(),
            'claim_id' => $schema->string()->min(1)->max(128)->description('Active server-issued claim UUID.')->required(),
            'if_version' => $schema->integer()->min(1)->description('Expected current version of the handoff row.')->required(),
            'verdict' => $schema->string()->enum(['approved', 'changes_requested', 'completed', 'closed'])->description('Final verdict state.')->required(),
            'summary' => $schema->string()->min(1)->max(2000)->description('Summary of the completed work or review.')->required(),
            'evidence_artifact_id' => $schema->string()->max(128)->description('Optional artifact ID carrying verification evidence.')->nullable(),
            'idempotency_key' => $schema->string()->min(1)->max(128)->description('Unique key for idempotent retries.')->required(),
        ];
    }
}
