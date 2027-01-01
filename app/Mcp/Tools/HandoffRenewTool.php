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

#[Description('Use when renewing an active handoff lease that you hold on a protected Team Handoffs board. Requires matching claim_id, signed actor_id, if_version, and lease_until > server_now.')]
#[Name('handoff_renew')]
#[Title('Renew handoff lease')]
#[IsReadOnly(false)]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class HandoffRenewTool extends HandoffTool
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
                    'description' => 'Renew a claim lease before it expires.',
                    'arguments' => [
                        'board_id' => 'abc123def456x',
                        'doc_id' => 'handoff-1',
                        'claim_id' => 'claim-1',
                        'if_version' => 2,
                        'lease_seconds' => 600,
                        'idempotency_key' => 'renew-handoff-1-v2',
                    ],
                ],
            ],
        ],
    ];

    public function handle(Request $request): ResponseFactory
    {
        $startedAt = hrtime(true);
        McpContext::requireScope('data:write', 'handoff_renew');

        $validated = $request->validate([
            'board_id' => ['required', 'string', 'max:128'],
            'doc_id' => self::DOC_ID_RULE,
            'claim_id' => ['required', 'string', 'min:1', 'max:128'],
            'if_version' => ['required', 'integer', 'min:1'],
            'lease_seconds' => ['nullable', 'integer', 'min:10', 'max:86400'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:128'],
        ]);

        return $this->sendHandoff('handoff_renew', $startedAt, $validated['board_id'], 'renew', [
            'doc_id' => $validated['doc_id'],
            'claim_id' => $validated['claim_id'],
            'if_version' => (int) $validated['if_version'],
            'lease_seconds' => (int) ($validated['lease_seconds'] ?? 300),
            'idempotency_key' => $validated['idempotency_key'],
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'board_id' => $schema->string()->min(1)->max(128)->description('The protected handoffs board artifact ID.')->required(),
            'doc_id' => $schema->string()->min(1)->max(128)->description('Handoff document ID.')->required(),
            'claim_id' => $schema->string()->min(1)->max(128)->description('Active server-issued claim UUID.')->required(),
            'if_version' => $schema->integer()->min(1)->description('Expected current version of the handoff row.')->required(),
            'lease_seconds' => $schema->integer()->min(10)->max(86400)->description('Extended lease duration in seconds (default 300).')->nullable(),
            'idempotency_key' => $schema->string()->min(1)->max(128)->description('Unique key for idempotent retries.')->required(),
        ];
    }
}
