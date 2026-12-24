<?php

use App\Models\Team;
use App\Services\Billing\FakeUsage;
use App\Services\Billing\UsageContract;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const PATCH_ARTIFACT_ID = 'abc123def4567';

test('deploy_artifact patch mode sends mode=patch and remove to Worker without requiring entrypoint', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-685-patch']);
    $token = remoteMcpToken($team);

    Http::fake([
        'worker.test/v1/artifacts/'.PATCH_ARTIFACT_ID => Http::response([
            'id' => PATCH_ARTIFACT_ID, 'version' => 1, 'sharing' => 'team', 'tier' => 'secure', 'title' => 'Dashboard',
        ]),
        'worker.test/v1/artifacts/'.PATCH_ARTIFACT_ID.'/versions' => Http::response([
            'id' => PATCH_ARTIFACT_ID, 'version' => 2, 'tier' => 'secure', 'sharing' => 'team',
            'url' => 'https://worker.test/p/'.PATCH_ARTIFACT_ID.'/', 'missing_files' => [],
        ], 201),
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'artifact_id' => PATCH_ARTIFACT_ID,
                'base_version' => 1,
                'mode' => 'patch',
                'files' => [
                    ['path' => 'data.json', 'content' => '{"updated":true}'],
                ],
                'remove' => ['old.csv'],
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', false);

    expect($response->json('result.structuredContent.version'))->toBe(2);

    Http::assertSent(fn (Request $req): bool => str_ends_with($req->url(), '/versions')
        && $req['mode'] === 'patch'
        && $req['remove'] === ['old.csv']
        && $req['manifest']['files'][0]['path'] === 'data.json');
});

test('deploy_artifact fails closed on patch/remove without artifact_id, bad json, or invalid remove path', function (array $arguments) {
    $team = Team::factory()->create(['slug' => 'rub-685-neg']);
    $token = remoteMcpToken($team);

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => $arguments],
    ])->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0._meta.artfct.errorCode', 'invalid_request');
})->with([
    'patch without artifact_id' => [['mode' => 'patch', 'files' => [['path' => 'data.json', 'content' => '{}']]]],
    'remove without artifact_id' => [['remove' => ['old.csv'], 'html' => '<h1>x</h1>']],
    'malformed json in patch' => [['artifact_id' => PATCH_ARTIFACT_ID, 'base_version' => 1, 'mode' => 'patch', 'files' => [['path' => 'data.json', 'content' => '{broken']]]],
    'traversal in remove' => [['artifact_id' => PATCH_ARTIFACT_ID, 'base_version' => 1, 'mode' => 'patch', 'remove' => ['../secret']]],
    'reserved prefix in remove' => [['artifact_id' => PATCH_ARTIFACT_ID, 'base_version' => 1, 'mode' => 'patch', 'remove' => ['__artfct/db/x']]],
]);
