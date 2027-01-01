<?php

use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Pest\Browser\Api\AwaitableWebpage;

uses(RefreshDatabase::class);

test('the review card shows a seat joining while on screen, escapes seat text, and sends its two actions to the host', function () {
    $team = Team::factory()->create();
    $card = $this->withToken(remoteMcpToken($team))->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read',
        'params' => ['uri' => 'ui://artfct/review-card'],
    ])->assertOk()->json('result.contents.0.text');
    Route::get('/__review-card-iframe', fn () => response($card));
    Route::get('/__review-card-host', fn () => response(<<<'HTML'
        <!doctype html>
        <title>Review card host fixture</title>
        <script>
        const start = {
            review_id: 'rev_cardtest1', state: 'open', can_record_outcome: true, title: 'Rollout plan',
            label: 'v1 not reviewed', question: 'Is this safe to ship?', warnings: [],
            seats: [
                {label: 'Security', joined: false, is_author: false, invite: 'Join Artfct review rev_cardtest1, seat aaaa1111.'},
                {label: 'Product', joined: false, is_author: false, invite: 'Join Artfct review rev_cardtest1, seat bbbb2222.'},
            ],
        };
        const joined = {
            ...start,
            seats: [
                {label: 'Security', joined: true, is_author: false, app: 'Codex', says_it_is: 'gpt-5', verdict: {verdict: 'approve', version: 1, stale: false}, last_checked_in_at: new Date(Date.now() - 120000).toISOString()},
                {label: '<img src=x onerror="document.body.dataset.pwned=1">', joined: false, is_author: false, invite: 'Join Artfct review rev_cardtest1, seat bbbb2222.'},
            ],
        };
        window.addEventListener('message', ({source, data}) => {
            if (source !== document.querySelector('iframe').contentWindow) return;
            const reply = (result) => source.postMessage({jsonrpc: '2.0', id: data.id, result}, '*');
            switch (data.method) {
                case 'ui/initialize':
                    reply({hostCapabilities: {}, hostContext: {theme: 'light'}});
                    break;
                case 'ui/notifications/initialized':
                    source.postMessage({jsonrpc: '2.0', method: 'ui/notifications/tool-result', params: {structuredContent: start}}, '*');
                    break;
                case 'tools/call':
                    window.refreshArguments = data.params.arguments;
                    reply({structuredContent: joined});
                    break;
                case 'ui/message':
                    document.querySelector('output').textContent = data.params.content[0].text;
                    reply({});
                    break;
                default:
                    reply({});
            }
        });
        </script>
        <iframe title="Artfct review" sandbox="allow-scripts" src="/__review-card-iframe" style="width: 100%; height: 640px; border: 0"></iframe>
        <output></output>
        HTML));

    $host = visit('/__review-card-host')->resize(1440, 900);
    $host->withinFrame('iframe', function (AwaitableWebpage $page) {
        $page->assertSee('Rollout plan')
            ->assertSee('Waiting for an agent to join');
    });

    // The card refreshes about every 20 seconds while on screen.
    sleep(21);

    $host->withinFrame('iframe', function (AwaitableWebpage $page) {
        $page->assertSee('Says approve on v1')
            ->assertSee('Codex')
            ->assertSee('<img src=x onerror="document.body.dataset.pwned=1">')
            ->click('button[aria-label^="Copy invite"]')
            ->assertSee('Could not copy. Ask in the chat for this invite again.')
            ->click('#record')
            ->assertSee('Sent to this conversation.');
    });

    $host->assertScript('window.refreshArguments.refresh', true)
        ->assertScript('document.body.dataset.pwned ?? "none"', 'none')
        ->assertScript('document.querySelector("output").textContent', 'Record the outcome of Artfct review rev_cardtest1. Call review_status, draft a closing note for me to confirm, then call review_close.');

    $host->resize(1440, 900)->screenshot(false, 'review-card-desktop.png');
    $host->resize(390, 844)->screenshot(false, 'review-card-mobile.png');
});
