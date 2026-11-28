<?php

declare(strict_types=1);

use App\Models\Team;
use Illuminate\Support\Facades\Http;

function mcpAppsInitialize($test, string $token): string
{
    $init = $test->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json, text/event-stream',
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'clientInfo' => ['name' => 'antigravity-test', 'version' => '1.0.0'],
            'capabilities' => [],
        ],
    ]);

    $init->assertOk()
        ->assertJsonPath('result.capabilities.resources.listChanged', false);

    return (string) $init->headers->get('MCP-Session-Id');
}

test('exposes MCP App UI resources and Antigravity entrypoints on Artfct tools', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $sessionId = mcpAppsInitialize($this, $token);

    $headers = [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
        'MCP-Session-Id' => $sessionId,
    ];

    $resources = $this->withHeaders($headers)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'resources/list',
        'params' => [],
    ])->assertOk();

    $byUri = collect($resources->json('result.resources'))->keyBy('uri');

    expect($byUri->has('ui://artfct/preview.html'))->toBeTrue()
        ->and($byUri->has('ui://artfct/library.html'))->toBeTrue()
        ->and($byUri['ui://artfct/preview.html']['mimeType'])->toBe('text/html;profile=mcp-app')
        ->and($byUri['ui://artfct/library.html']['mimeType'])->toBe('text/html;profile=mcp-app')
        ->and($byUri['ui://artfct/preview.html']['_meta']['ui']['prefersBorder'])->toBeTrue()
        ->and($byUri['ui://artfct/library.html']['_meta']['ui']['prefersBorder'])->toBeFalse();

    $tools = $this->withHeaders($headers)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/list',
        'params' => [],
    ])->assertOk();

    $byName = collect($tools->json('result.tools'))->keyBy('name');

    expect($byName['deploy_artifact']['_meta']['ui']['resourceUri'])->toBe('ui://artfct/preview.html')
        ->and($byName['get_artifact']['_meta']['ui']['resourceUri'])->toBe('ui://artfct/preview.html')
        ->and($byName['list_artifacts']['_meta']['ui']['resourceUri'])->toBe('ui://artfct/library.html')
        ->and($byName['list_artifacts']['_meta']['com.google.antigravity/ui']['entrypoints'])->toBe([
            ['type' => 'aux_pane', 'title' => 'Artfct Library'],
            ['type' => 'global', 'title' => 'Artfct Library'],
        ]);
});

test('serves self-contained HTML for both ui:// MCP App resources', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $sessionId = mcpAppsInitialize($this, $token);

    $headers = [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
        'MCP-Session-Id' => $sessionId,
    ];

    foreach (['ui://artfct/preview.html', 'ui://artfct/library.html'] as $index => $uri) {
        $read = $this->withHeaders($headers)->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 10 + $index,
            'method' => 'resources/read',
            'params' => ['uri' => $uri],
        ])->assertOk();

        $content = $read->json('result.contents.0');

        expect($content['uri'])->toBe($uri)
            ->and($content['mimeType'])->toBe('text/html;profile=mcp-app')
            ->and($content['text'])->toContain('<!doctype html>')
            ->and($content['text'])->toContain('ui/initialize')
            ->and($content['_meta']['ui'])->toBeArray();
    }
});

test('list_artifacts succeeds with empty arguments for Antigravity entrypoint launches', function () {
    config(['services.worker.base_url' => 'https://worker.test']);

    Http::fake([
        'worker.test/v1/orgs/*' => Http::response([
            'artifacts' => [
                [
                    'id' => 'abc123def4567',
                    'title' => 'Q4 Launch Priority Update',
                    'description' => 'Latest launch priorities.',
                    'sharing' => 'team',
                    'edit_access' => 'view',
                    'kind' => 'html',
                    'version' => 2,
                    'created_at' => '2026-11-20T10:00:00Z',
                    'updated_at' => '2026-11-26T16:30:00Z',
                    'owner_user_id' => 'user_1',
                    'can_edit' => false,
                    'can_change_sharing' => false,
                    'provenance' => ['agent' => 'antigravity', 'repo_url' => null, 'commit_sha' => null],
                    'revoked_at' => null,
                ],
            ],
            'next_cursor' => null,
        ], 200),
    ]);

    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $sessionId = mcpAppsInitialize($this, $token);

    $call = $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
        'MCP-Session-Id' => $sessionId,
    ])->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 20,
        'method' => 'tools/call',
        'params' => [
            'name' => 'list_artifacts',
            'arguments' => (object) [],
        ],
    ])->assertOk();

    expect($call->json('result.isError'))->not->toBeTrue()
        ->and($call->json('result.structuredContent.artifacts.0.id'))->toBe('abc123def4567');
});
