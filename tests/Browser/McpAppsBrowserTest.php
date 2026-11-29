<?php

use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Pest\Browser\Api\AwaitableWebpage;

uses(RefreshDatabase::class);

test('the MCP library iframe browses, previews and attaches an artifact through the host bridge', function () {
    $team = Team::factory()->create();
    $library = $this->withToken(remoteMcpToken($team))->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read',
        'params' => ['uri' => 'ui://artfct/library'],
    ])->assertOk()->json('result.contents.0.text');
    Route::get('/__mcp-library-iframe', fn () => response($library));
    Route::get('/__mcp-library-host', fn () => response(<<<'HTML'
        <!doctype html>
        <title>MCP library host fixture</title>
        <script>
        const artifact = {id: 'launch123', version: 3, title: 'Launch decision', view_url: 'https://artfct.dev/a/launch123'};
        window.addEventListener('message', ({source, data}) => {
            if (source !== document.querySelector('iframe').contentWindow) return;
            const send = (message) => source.postMessage({jsonrpc: '2.0', ...message}, '*');
            const reply = (result) => send({id: data.id, result});
            switch (data.method) {
                case 'ui/initialize':
                    reply({hostCapabilities: {updateModelContext: {text: {}}}, hostContext: {theme: 'dark'}});
                    break;
                case 'ui/notifications/initialized':
                    send({method: 'ui/notifications/tool-result', params: {structuredContent: {organization_name: 'Design team'}}});
                    break;
                case 'tools/call':
                    if (data.params.name === 'list_artifacts') {
                        reply({structuredContent: {artifacts: [{...artifact, title: 'Recent decision'}]}});
                    } else if (data.params.name === 'search_artifacts' && data.params.arguments.query === 'Launch') {
                        reply({structuredContent: {results: [artifact]}});
                    } else if (data.params.name === 'read_artifact' && data.params.arguments.version === 3) {
                        reply({structuredContent: {content: {text: 'Launch approved.'}, next_offset: null}});
                    } else {
                        reply({isError: true});
                    }
                    break;
                case 'ui/update-model-context':
                    document.querySelector('output').textContent = data.params.content[0].text;
                    reply({});
                    break;
            }
        });
        </script>
        <iframe title="Artfct library" sandbox="allow-scripts" src="/__mcp-library-iframe" style="width: 100%; height: 85vh; border: 0"></iframe>
        <output></output>
        HTML));

    $host = visit('/__mcp-library-host');
    $host->withinFrame('iframe', function (AwaitableWebpage $page) {
        $page->assertSee('Design team')
            ->assertSee('Recent decision')
            ->assertScript('getComputedStyle(document.body).backgroundColor', 'rgb(27, 26, 24)')
            ->fill('#query', 'Launch')
            ->click('#submit')
            ->assertSee('Launch decision')
            ->assertDontSee('Recent decision')
            ->click('[aria-label="Preview text for Launch decision"]')
            ->assertSee('Launch approved.')
            ->click('[aria-label="Use Launch decision in chat"]')
            ->assertSee('Added Launch decision to this chat.');
    });
    $host->assertScript(
        'document.querySelector("output").textContent',
        "Artfct artifact ID: launch123\nVersion: 3\nhttps://artfct.dev/a/launch123",
    );

    $host->script(<<<'JS'
        document.querySelector('iframe').contentWindow.postMessage({
            jsonrpc: '2.0',
            method: 'ui/notifications/host-context-changed',
            params: {'openai/deepLink': {url: '/'}},
        }, '*');
        JS);
    $host->withinFrame('iframe', fn (AwaitableWebpage $page) => $page->assertSee('Recent decision'));
});
