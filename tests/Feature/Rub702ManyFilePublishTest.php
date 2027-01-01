<?php

use App\Enums\FeatureReleaseState;
use App\Models\ArtifactTypeAssignment;
use App\Models\FeatureRelease;
use App\Models\Team;
use App\Services\Billing\FakeUsage;
use App\Services\Billing\UsageContract;
use App\Services\FeatureFlags;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * RUB-702: deploy_artifact failed with a generic -32603 after 30-60s on
 * bundles well under the advertised 500-file / 8 MiB limits (74-file create,
 * 18-file patch), while 2-file patches succeeded. Failed attempts consumed
 * version numbers and surfaced no artifact id to reconcile against.
 */

const RUB702_NEW_ID = 'rub702file001';
const RUB702_ARTIFACT_ID = 'rub702exist01';

test('74-file create uploads every missing file once and returns version 1', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-702-create']);
    $token = remoteMcpToken($team);

    $files = [['path' => 'index.html', 'content' => '<!doctype html><title>Report</title><p>ok</p>']];
    $hashes = [hash('sha256', $files[0]['content'])];
    for ($i = 1; $i < 74; $i++) {
        $content = json_encode(['i' => $i]);
        $files[] = ['path' => "data/f{$i}.json", 'content' => $content];
        $hashes[] = hash('sha256', $content);
    }

    Http::fake([
        'worker.test/v1/artifacts' => Http::response([
            'id' => RUB702_NEW_ID, 'version' => 1, 'tier' => 'secure', 'sharing' => 'private',
            'url' => 'https://worker.test/p/'.RUB702_NEW_ID.'/', 'missing_files' => $hashes,
        ], 201),
        'worker.test/v1/artifacts/'.RUB702_NEW_ID.'/files/*' => Http::response('', 204),
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'files' => $files, 'entrypoint' => 'index.html', 'sharing' => 'private',
        ]],
    ])->assertOk()->assertJsonPath('result.isError', false);

    expect($response->json('result.structuredContent.id'))->toBe(RUB702_NEW_ID)
        ->and($response->json('result.structuredContent.version'))->toBe(1)
        ->and($response->json('result.structuredContent.created'))->toBeTrue();

    $puts = Http::recorded()->filter(fn ($pair) => $pair[0]->method() === 'PUT')->values();
    expect($puts)->toHaveCount(74);

    $urls = $puts->map(fn ($pair) => $pair[0]->url())->all();
    expect(array_unique($urls))->toHaveCount(74);
});

test('18-file patch retries retryable upload contention and publishes version 2', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-702-patch']);
    $token = remoteMcpToken($team);

    $files = [];
    $hashes = [];
    for ($i = 0; $i < 18; $i++) {
        $content = json_encode(['patch' => $i]);
        $files[] = ['path' => "data/p{$i}.json", 'content' => $content];
        $hashes[] = hash('sha256', $content);
    }

    $attempts = [];
    Http::fake([
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID => Http::response([
            'id' => RUB702_ARTIFACT_ID, 'version' => 1, 'sharing' => 'private', 'tier' => 'private', 'title' => 'Report',
        ]),
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID.'/versions' => Http::response([
            'id' => RUB702_ARTIFACT_ID, 'version' => 2, 'tier' => 'private', 'sharing' => 'private',
            'url' => 'https://worker.test/p/'.RUB702_ARTIFACT_ID.'/', 'missing_files' => $hashes,
        ], 201),
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID.'/files/*' => function (Request $req) use (&$attempts) {
            $hash = basename((string) parse_url($req->url(), PHP_URL_PATH));
            $attempts[$hash] = ($attempts[$hash] ?? 0) + 1;
            if ($attempts[$hash] === 1) {
                return Http::response([
                    'error' => ['code' => 'internal_error', 'message' => 'busy', 'details' => ['retryable' => true]],
                ], 503);
            }

            return Http::response('', 204);
        },
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'artifact_id' => RUB702_ARTIFACT_ID, 'base_version' => 1, 'mode' => 'patch', 'files' => $files,
        ]],
    ])->assertOk()->assertJsonPath('result.isError', false);

    expect($response->json('result.structuredContent.version'))->toBe(2)
        ->and($attempts)->toHaveCount(18);

    foreach ($attempts as $count) {
        expect($count)->toBe(2);
    }
});

test('a failed upload returns a structured error naming the reserved artifact and version', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-702-failure']);
    $token = remoteMcpToken($team);

    $files = [
        ['path' => 'index.html', 'content' => '<!doctype html><title>Report</title><p>ok</p>'],
        ['path' => 'data.json', 'content' => '{}'],
    ];
    $hashes = array_map(fn (array $f) => hash('sha256', $f['content']), $files);

    Http::fake([
        'worker.test/v1/artifacts' => Http::response([
            'id' => RUB702_NEW_ID, 'version' => 1, 'tier' => 'secure', 'sharing' => 'private',
            'url' => 'https://worker.test/p/'.RUB702_NEW_ID.'/', 'missing_files' => $hashes,
        ], 201),
        'worker.test/v1/artifacts/'.RUB702_NEW_ID.'/files/*' => Http::response([
            'error' => ['code' => 'internal_error', 'message' => 'boom'],
        ], 500),
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'files' => $files, 'entrypoint' => 'index.html', 'sharing' => 'private',
        ]],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('deployment_rejected')
        ->and($response->json('result.structuredContent.retryable'))->toBeTrue()
        ->and($response->json('result.structuredContent.artifact_id'))->toBe(RUB702_NEW_ID)
        ->and($response->json('result.structuredContent.version'))->toBe(1)
        ->and($response->json('result.structuredContent.reference_id'))->toBeString()->not->toBeEmpty();

    // Nothing was published into Laravel-side indexes for the failed upload.
    expect(ArtifactTypeAssignment::query()->where('team_id', $team->id)->where('artifact_id', RUB702_NEW_ID)->exists())->toBeFalse();
});

test('patch declaring a db collection and seed with 7 files publishes and sends the db manifest', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-702-db']);
    $token = remoteMcpToken($team);

    FeatureRelease::factory()->create([
        'key' => 'artifact-db',
        'state' => FeatureReleaseState::SelectedTeams,
        'selected_team_ids' => [$team->id],
    ]);
    app(FeatureFlags::class)->flush();

    $files = [];
    $hashes = [];
    for ($i = 0; $i < 7; $i++) {
        $content = json_encode(['db' => $i]);
        $files[] = ['path' => "data/d{$i}.json", 'content' => $content];
        $hashes[] = hash('sha256', $content);
    }

    Http::fake([
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID => Http::response([
            'id' => RUB702_ARTIFACT_ID, 'version' => 6, 'sharing' => 'private', 'tier' => 'private', 'title' => 'Report',
        ]),
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID.'/versions' => Http::response([
            'id' => RUB702_ARTIFACT_ID, 'version' => 7, 'tier' => 'private', 'sharing' => 'private',
            'url' => 'https://worker.test/p/'.RUB702_ARTIFACT_ID.'/', 'missing_files' => $hashes,
        ], 201),
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID.'/files/*' => Http::response('', 204),
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'artifact_id' => RUB702_ARTIFACT_ID,
            'base_version' => 6,
            'mode' => 'patch',
            'files' => $files,
            'db' => [
                'collections' => ['assessments' => ['index' => 'status']],
                'seed' => [['collection' => 'assessments', 'doc_id' => 'a1', 'body' => ['status' => 'new']]],
            ],
        ]],
    ])->assertOk()->assertJsonPath('result.isError', false);

    expect($response->json('result.structuredContent.version'))->toBe(7);

    Http::assertSent(fn (Request $req): bool => $req->method() === 'POST'
        && str_ends_with($req->url(), '/versions')
        && ($req['manifest']['db']['collections']['assessments']['index'] ?? null) === 'status'
        && ($req['manifest']['db']['seed'][0]['doc_id'] ?? null) === 'a1');
});

test('parallel uploads prefer stale_base over a sibling failure that comes first in the chunk', function (string $siblingKind) {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-702-stale-'.$siblingKind]);
    $token = remoteMcpToken($team);

    // Chunk order is the sibling failure first, then the stale_base, then a
    // success. Sequential uploads always surfaced stale_base first; in
    // parallel the sibling that loses the artifact lock to the stale
    // detector surfaces version_conflict (or 404 once the pending version
    // is gone), and chunk order must not hide the stale_base verdict.
    $siblingContent = '{"sibling":true}';
    $staleContent = '{"stale":true}';
    $okContent = '{"ok":true}';
    $siblingHash = hash('sha256', $siblingContent);
    $staleHash = hash('sha256', $staleContent);
    $okHash = hash('sha256', $okContent);

    $attempts = [];
    Http::fake([
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID => Http::response([
            'id' => RUB702_ARTIFACT_ID, 'version' => 1, 'sharing' => 'private', 'tier' => 'private', 'title' => 'Report',
        ]),
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID.'/versions' => Http::response([
            'id' => RUB702_ARTIFACT_ID, 'version' => 2, 'tier' => 'private', 'sharing' => 'private',
            'url' => 'https://worker.test/p/'.RUB702_ARTIFACT_ID.'/', 'missing_files' => [$siblingHash, $staleHash, $okHash],
        ], 201),
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID.'/files/*' => function (Request $req) use (&$attempts, $siblingHash, $staleHash, $siblingKind) {
            $hash = basename((string) parse_url($req->url(), PHP_URL_PATH));
            $attempts[$hash] = ($attempts[$hash] ?? 0) + 1;

            if ($hash === $staleHash) {
                return Http::response([
                    'error' => ['code' => 'stale_base', 'message' => 'stale', 'details' => ['base_version' => 1, 'live_version' => 3]],
                ], 409);
            }

            if ($hash === $siblingHash) {
                return $siblingKind === 'conflict'
                    ? Http::response(['error' => ['code' => 'version_conflict', 'message' => 'conflict']], 409)
                    : Http::response(['error' => ['code' => 'artifact_not_found', 'message' => 'gone']], 404);
            }

            return Http::response('', 204);
        },
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'artifact_id' => RUB702_ARTIFACT_ID, 'base_version' => 1, 'mode' => 'patch',
            'files' => [
                ['path' => 'sibling.json', 'content' => $siblingContent],
                ['path' => 'stale.json', 'content' => $staleContent],
                ['path' => 'ok.json', 'content' => $okContent],
            ],
        ]],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('stale_base')
        ->and($response->json('result.structuredContent.code'))->toBe('stale_base')
        ->and($response->json('result.structuredContent.retryable'))->toBeFalse()
        ->and($response->json('result.structuredContent.artifact_id'))->toBe(RUB702_ARTIFACT_ID)
        ->and($response->json('result.structuredContent.base_version'))->toBe(1)
        ->and($response->json('result.structuredContent.live_version'))->toBe(3)
        ->and($response->json('result.structuredContent.current_version'))->toBe(3);

    // 409 responses are never retried, stale_base included.
    foreach ([$siblingHash, $staleHash, $okHash] as $hash) {
        expect($attempts[$hash] ?? 0)->toBe(1);
    }
})->with([
    'sibling version_conflict first' => ['conflict'],
    'sibling 404 first' => ['not_found'],
]);

test('publish budget exhaustion stops new upload chunks and returns the structured error', function () {
    configureArtifactLinks();
    // Budget is Octane's limit minus the 3s post-publish margin: 2s here.
    config(['services.worker.base_url' => 'https://worker.test', 'octane.max_execution_time' => 5]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-702-budget']);
    $token = remoteMcpToken($team);

    $files = [['path' => 'index.html', 'content' => '<!doctype html><title>Report</title><p>ok</p>']];
    $hashes = [hash('sha256', $files[0]['content'])];
    for ($i = 1; $i < 74; $i++) {
        $content = json_encode(['i' => $i]);
        $files[] = ['path' => "data/f{$i}.json", 'content' => $content];
        $hashes[] = hash('sha256', $content);
    }

    $attempts = 0;
    $slept = false;
    Http::fake([
        'worker.test/v1/artifacts' => Http::response([
            'id' => RUB702_NEW_ID, 'version' => 1, 'tier' => 'secure', 'sharing' => 'private',
            'url' => 'https://worker.test/p/'.RUB702_NEW_ID.'/', 'missing_files' => $hashes,
        ], 201),
        'worker.test/v1/artifacts/'.RUB702_NEW_ID.'/files/*' => function () use (&$attempts, &$slept) {
            $attempts++;
            if (! $slept) {
                $slept = true;
                sleep(3);
            }

            return Http::response('', 204);
        },
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'files' => $files, 'entrypoint' => 'index.html', 'sharing' => 'private',
        ]],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('upstream_unavailable')
        ->and($response->json('result.structuredContent.retryable'))->toBeTrue()
        ->and($response->json('result.structuredContent.artifact_id'))->toBe(RUB702_NEW_ID)
        ->and($response->json('result.structuredContent.version'))->toBe(1)
        ->and($response->json('result.structuredContent.reference_id'))->toBeString()->not->toBeEmpty()
        // Only the first chunk of 8 started. The budget was spent during
        // it, so no later chunk was started against a dead deadline.
        ->and($attempts)->toBe(8);
});

test('a create slower than the old fixed timeout still completes within the publish budget', function () {
    configureArtifactLinks();
    // Budget is 12s here, above the previous fixed 10s create timeout.
    config(['services.worker.base_url' => 'https://worker.test', 'octane.max_execution_time' => 16]);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-702-slow-create']);
    $token = remoteMcpToken($team);

    $files = [
        ['path' => 'index.html', 'content' => '<!doctype html><title>Report</title><p>ok</p>'],
        ['path' => 'data.json', 'content' => '{}'],
    ];
    $hashes = array_map(fn (array $f) => hash('sha256', $f['content']), $files);

    Http::fake([
        'worker.test/v1/artifacts' => function () use ($hashes) {
            sleep(11);

            return Http::response([
                'id' => RUB702_NEW_ID, 'version' => 1, 'tier' => 'secure', 'sharing' => 'private',
                'url' => 'https://worker.test/p/'.RUB702_NEW_ID.'/', 'missing_files' => $hashes,
            ], 201);
        },
        'worker.test/v1/artifacts/'.RUB702_NEW_ID.'/files/*' => Http::response('', 204),
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'files' => $files, 'entrypoint' => 'index.html', 'sharing' => 'private',
        ]],
    ])->assertOk()->assertJsonPath('result.isError', false);

    expect($response->json('result.structuredContent.id'))->toBe(RUB702_NEW_ID)
        ->and($response->json('result.structuredContent.version'))->toBe(1);
});

test('a version create timeout returns the artifact id and a reference id', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-702-create-timeout']);
    $token = remoteMcpToken($team);

    Http::fake([
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID => Http::response([
            'id' => RUB702_ARTIFACT_ID, 'version' => 1, 'sharing' => 'private', 'tier' => 'private', 'title' => 'Report',
        ]),
        'worker.test/v1/artifacts/'.RUB702_ARTIFACT_ID.'/versions' => function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        },
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'artifact_id' => RUB702_ARTIFACT_ID, 'base_version' => 1, 'mode' => 'patch',
            'files' => [['path' => 'data.json', 'content' => '{}']],
        ]],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('upstream_unavailable')
        ->and($response->json('result.structuredContent.retryable'))->toBeTrue()
        ->and($response->json('result.structuredContent.artifact_id'))->toBe(RUB702_ARTIFACT_ID)
        ->and($response->json('result.structuredContent.reference_id'))->toBeString()->not->toBeEmpty();
});

test('retryable upload contention that never clears exhausts attempts and fails structured', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-702-exhausted']);
    $token = remoteMcpToken($team);

    $files = [
        ['path' => 'index.html', 'content' => '<!doctype html><title>Report</title><p>ok</p>'],
        ['path' => 'data.json', 'content' => '{}'],
    ];
    $hashes = array_map(fn (array $f) => hash('sha256', $f['content']), $files);

    $attempts = [];
    Http::fake([
        'worker.test/v1/artifacts' => Http::response([
            'id' => RUB702_NEW_ID, 'version' => 1, 'tier' => 'secure', 'sharing' => 'private',
            'url' => 'https://worker.test/p/'.RUB702_NEW_ID.'/', 'missing_files' => $hashes,
        ], 201),
        'worker.test/v1/artifacts/'.RUB702_NEW_ID.'/files/*' => function (Request $req) use (&$attempts) {
            $hash = basename((string) parse_url($req->url(), PHP_URL_PATH));
            $attempts[$hash] = ($attempts[$hash] ?? 0) + 1;

            return Http::response([
                'error' => ['code' => 'internal_error', 'message' => 'busy', 'details' => ['retryable' => true]],
            ], 503);
        },
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'files' => $files, 'entrypoint' => 'index.html', 'sharing' => 'private',
        ]],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('deployment_rejected')
        ->and($response->json('result.structuredContent.retryable'))->toBeTrue()
        ->and($response->json('result.structuredContent.artifact_id'))->toBe(RUB702_NEW_ID)
        ->and($response->json('result.structuredContent.version'))->toBe(1)
        ->and($response->json('result.structuredContent.reference_id'))->toBeString()->not->toBeEmpty();

    foreach ($attempts as $count) {
        expect($count)->toBe(4);
    }
});
