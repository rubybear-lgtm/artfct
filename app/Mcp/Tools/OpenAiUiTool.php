<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Tool;

abstract class OpenAiUiTool extends Tool
{
    /** @var array<string, mixed>|null */
    protected ?array $meta = [
        'ui' => ['visibility' => ['app']],
        'artfct' => [
            'contractVersion' => '1.0.0',
            'toolVersion' => '1.0.0',
            'owner' => 'artfct-mcp',
            'requiredScopes' => ['artifacts:read'],
            'compatibility' => 'stable',
            'examples' => [['description' => 'Invoked by the host UI.']],
        ],
    ];
}
