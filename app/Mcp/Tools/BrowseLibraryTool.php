<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\LibraryBrowser;
use App\Mcp\Support\McpContext;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('browse_library')]
#[Title('Artfct Library')]
#[Description('Use when the person wants to browse the workspace library interactively. Use search_artifacts when you need to find sources for your own work.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
#[RendersApp(LibraryBrowser::class)]
final class BrowseLibraryTool extends Tool
{
    /** @var array<string, mixed>|null */
    protected ?array $meta = [
        'artfct' => [
            'contractVersion' => '1.0.0',
            'toolVersion' => '1.0.0',
            'owner' => 'artfct-mcp',
            'requiredScopes' => ['artifacts:read'],
            'compatibility' => 'stable',
            'examples' => [['description' => 'Open the library browser.']],
        ],
        'com.google.antigravity/ui' => ['entrypoints' => [
            ['type' => 'global', 'title' => 'Artfct Library'],
            ['type' => 'aux_pane', 'title' => 'Artfct Library'],
        ]],
        'openai/ui' => ['entrypoints' => [['type' => 'global'], ['type' => 'thread']]],
    ];

    public function toArray(): array
    {
        return parent::toArray() + [
            'icons' => [['src' => asset('icon-512.png'), 'mimeType' => 'image/png', 'sizes' => ['512x512']]],
        ];
    }

    public function handle(): ResponseFactory
    {
        McpContext::requireScope('artifacts:read', 'browse_library');

        return Response::structured([
            'organization_name' => McpContext::team()->name,
            'message' => 'Search the workspace in the library view, or ask to search Artfct in this conversation.',
        ]);
    }
}
