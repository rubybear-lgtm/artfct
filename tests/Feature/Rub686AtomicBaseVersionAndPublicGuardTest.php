<?php

use App\Enums\FeatureReleaseState;
use App\Models\FeatureRelease;
use App\Models\Team;
use App\Services\Billing\FakeUsage;
use App\Services\Billing\UsageContract;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const GUARD_ARTIFACT_ID = 'abc123def4567';

test('deploy_artifact without base_version keeps compatibility behavior while strict-write-guards is off', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-686-compat-nobase']);
    $token = remoteMcpToken($team);

    Http::fake([
        'worker.test/v1/artifacts/'.GUARD_ARTIFACT_ID.'/versions' => Http::response([
            'id' => GUARD_ARTIFACT_ID,
            'version' => 2,
            'url' => 'https://worker.test/p/'.GUARD_ARTIFACT_ID.'/',
            'created' => false,
            'missing_files' => [],
            'tier' => 'secure',
            'sharing' => 'team',
            'title' => 'Updated',
        ], 201),
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'artifact_id' => GUARD_ARTIFACT_ID,
                'html' => '<!doctype html><html><body><h1>Updated</h1></body></html>',
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', false);

    expect($response->json('result.structuredContent.base_version_checked'))->toBeFalse();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $req): bool => $req->method() === 'POST'
        && str_ends_with($req->url(), '/versions')
        && ! array_key_exists('base_version', $req->data())
        && $req['require_public_confirmation'] === true);
});

test('deploy_artifact with artifact_id and no base_version fails closed when strict-write-guards is enabled', function () {
    FeatureRelease::factory()->create([
        'key' => 'strict-write-guards',
        'state' => FeatureReleaseState::Released,
    ]);

    $team = Team::factory()->create(['slug' => 'rub-686-nobase']);
    $token = remoteMcpToken($team);
    Http::fake();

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
    Http::assertNothingSent();
});

test('deploy_artifact forwards base_version directly to Worker without pre-flight GET', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    FeatureRelease::factory()->create([
        'key' => 'strict-write-guards',
        'state' => FeatureReleaseState::Released,
    ]);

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

    // No racy pre-flight GET was made; only POST /versions with base_version and an always-on legacy confirmation flag.
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $req): bool => $req->method() === 'POST'
        && str_ends_with($req->url(), '/versions')
        && $req['base_version'] === 2
        && $req['require_public_confirmation'] === true);
});

test('edit_artifact forwards expected_sharing and expected_title and always-on legacy flag and surfaces public overwrite refusal regardless of strict-write-guards', function (bool $strict) {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    if ($strict) {
        FeatureRelease::factory()->create([
            'key' => 'strict-write-guards',
            'state' => FeatureReleaseState::Released,
        ]);
    }

    $team = Team::factory()->create(['slug' => 'rub-686-edit-'.($strict ? 'strict' : 'compat')]);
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
                'expected_title' => 'Wrong Title',
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('public_overwrite_requires_confirmation');

    Http::assertSent(fn (Request $req): bool => $req->method() === 'POST'
        && str_ends_with($req->url(), '/edits')
        && $req['expected_sharing'] === 'team'
        && $req['expected_title'] === 'Wrong Title'
        && $req['require_public_confirmation'] === true);
})->with([
    'strict-write-guards off' => [false],
    'strict-write-guards on' => [true],
]);

test('final upload public confirmation refusal is preserved over a sibling missing upload', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-706-upload-refusal']);
    $token = remoteMcpToken($team);
    $html = '<!doctype html><html><body><h1>Changed</h1></body></html>';
    $css = 'body { color: red; }';
    $htmlHash = hash('sha256', $html);
    $cssHash = hash('sha256', $css);

    Http::fake([
        'worker.test/v1/artifacts/'.GUARD_ARTIFACT_ID.'/versions' => Http::response([
            'id' => GUARD_ARTIFACT_ID,
            'version' => 2,
            'created' => true,
            'missing_files' => [$htmlHash, $cssHash],
        ], 201),
        'worker.test/v1/artifacts/'.GUARD_ARTIFACT_ID.'/files/'.$htmlHash.'*' => Http::response([], 404),
        'worker.test/v1/artifacts/'.GUARD_ARTIFACT_ID.'/files/'.$cssHash.'*' => Http::response([
            'error' => [
                'code' => 'version_conflict',
                'message' => 'Confirm the public audience with the person.',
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
            'name' => 'deploy_artifact',
            'arguments' => [
                'artifact_id' => GUARD_ARTIFACT_ID,
                'base_version' => 1,
                'files' => [
                    ['path' => 'index.html', 'content' => $html],
                    ['path' => 'style.css', 'content' => $css],
                ],
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('public_overwrite_requires_confirmation')
        ->and($response->json('result.content.0._meta.artfct.retryable'))->toBeFalse()
        ->and($response->json('result.content.0._meta.artfct.nextAction'))->toBe('get_artifact')
        ->and($response->json('result.structuredContent.phase'))->toBe('upload')
        ->and($response->json('result.structuredContent.worker_status'))->toBe(409)
        ->and($response->json('result.structuredContent.worker_code'))->toBe('version_conflict')
        ->and($response->json('result.structuredContent.reference_id'))->toBeString()->not->toBeEmpty()
        ->and($response->json('result.structuredContent.version'))->toBe(2);
});
