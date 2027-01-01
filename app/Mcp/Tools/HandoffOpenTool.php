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

#[Description('Use when opening a new work item on a protected Team Handoffs board. Idempotent on (board_id, doc_id, idempotency_key). Requires data:write and a credential with a signed actor_id claim.')]
#[Name('handoff_open')]
#[Title('Open handoff')]
#[IsReadOnly(false)]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class HandoffOpenTool extends HandoffTool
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
                    'description' => 'Open a review handoff for a draft artifact.',
                    'arguments' => [
                        'board_id' => 'abc123def456x',
                        'doc_id' => 'handoff-1',
                        'kind' => 'review',
                        'target_artifact_id' => 'abc123def789y',
                        'target_version' => 2,
                        'assignee' => 'claude',
                        'summary' => 'Please review the release notes draft.',
                        'idempotency_key' => 'open-handoff-1-v1',
                    ],
                ],
            ],
        ],
    ];

    public function handle(Request $request): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('data:write', 'handoff_open');

        $validated = $request->validate([
            'board_id' => ['required', 'string', 'max:128'],
            'doc_id' => self::DOC_ID_RULE,
            'kind' => ['required', 'string', 'max:64'],
            'target_artifact_id' => ['required', 'string', 'max:128'],
            'target_version' => ['required', 'integer', 'min:1'],
            'assignee' => ['required', 'string', 'max:64'],
            'summary' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:128'],
        ]);

        return $this->sendHandoff('handoff_open', $startedAt, $validated['board_id'], 'open', [
            'doc_id' => $validated['doc_id'],
            'kind' => $validated['kind'],
            'target_artifact_id' => $validated['target_artifact_id'],
            'target_version' => (int) $validated['target_version'],
            'assignee' => $validated['assignee'],
            'summary' => $validated['summary'],
            'idempotency_key' => $validated['idempotency_key'],
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'board_id' => $schema->string()->min(1)->max(128)->description('The protected handoffs board artifact ID.')->required(),
            'doc_id' => $schema->string()->min(1)->max(128)->description('Unique handoff document ID.')->required(),
            'kind' => $schema->string()->min(1)->max(64)->description('Handoff kind (e.g. review, edit, implement).')->required(),
            'target_artifact_id' => $schema->string()->min(1)->max(128)->description('Target artifact ID being handed off.')->required(),
            'target_version' => $schema->integer()->min(1)->description('Expected version of the target artifact.')->required(),
            'assignee' => $schema->string()->min(1)->max(64)->description('Target assignee key (e.g. codex, claude, any).')->required(),
            'summary' => $schema->string()->min(1)->max(2000)->description('Concise handoff summary.')->required(),
            'idempotency_key' => $schema->string()->min(1)->max(128)->description('Unique key for idempotent retries.')->required(),
        ];
    }
}
