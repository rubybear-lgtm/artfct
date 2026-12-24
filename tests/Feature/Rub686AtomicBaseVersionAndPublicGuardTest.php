<?php

use App\Models\Team;
use App\Services\Billing\FakeUsage;
use App\Services\Billing\UsageContract;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const GUARD_ARTIFACT_ID = 'abc123def4567';

test('deploy_artifact with artifact_id and no base_version fails closed pointing to get_artifact', function () {
    $team = Team::factory()->create(['slug' => 'rub-686-nobase']);
    $token = remoteMcpToken($team);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'artifact_id' => GUARD_ARTIFACT_ID,
                'html' => '<!doctype html><html><body><h1>Updated</h1></body></html>',
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('invalid_request')
        ->and($response->json('result.content.0._meta.artfct.nextAction'))->toBe('get_artifact');
});

test('deploy_artifact forwards base_version and expected_sharing directly to Worker without pre-flight GET', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-686-atomic']);
    $token = remoteMcpToken($team);

    Http::fake([
        'worker.test/v1/artifacts/'.GUARD_ARTIFACT_ID.'/versions' => Http::response([
            'error' => [
                'code' => 'version_conflict',
                'message' => 'This artifact is shared publicly. Pass expected_sharing: "public" to confirm overwriting a live public page.',
                'details' => [
                    'reason' => 'public_overwrite_requires_confirmation',
                    'live_sharing' => 'public',
                    'live_title' => 'Public Launch',
                ],
            ],
        ], 409),
    ]);

    $refused = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'artifact_id' => GUARD_ARTIFACT_ID,
                'base_version' => 2,
                'html' => '<!doctype html><html><body><h1>Updated</h1></body></html>',
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($refused->json('result.content.0._meta.artfct.errorCode'))->toBe('public_overwrite_requires_confirmation');

    // No racy pre-flight GET was made; only POST /versions with base_version.
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $req): bool => $req->method() === 'POST'
        && str_ends_with($req->url(), '/versions')
        && $req['base_version'] === 2);
});

test('edit_artifact forwards expected_sharing and surfaces public overwrite refusal', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-686-edit']);
    $token = remoteMcpToken($team);

    Http::fake([
        'worker.test/v1/artifacts/'.GUARD_ARTIFACT_ID.'/edits' => Http::response([
            'error' => [
                'code' => 'version_conflict',
                'message' => 'This artifact is shared publicly.',
                'details' => [
                    'reason' => 'public_overwrite_requires_confirmation',
                    'live_sharing' => 'public',
                    'live_title' => 'Public Launch',
                ],
            ],
        ], 409),
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => [
            'name' => 'edit_artifact',
            'arguments' => [
                'artifact_id' => GUARD_ARTIFACT_ID,
                'base_version' => 2,
                'edits' => [['old_text' => 'a', 'new_text' => 'b']],
                'expected_sharing' => 'team',
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('public_overwrite_requires_confirmation');

    Http::assertSent(fn (Request $req): bool => $req->method() === 'POST'
        && str_ends_with($req->url(), '/edits')
        && $req['expected_sharing'] === 'team');
});
