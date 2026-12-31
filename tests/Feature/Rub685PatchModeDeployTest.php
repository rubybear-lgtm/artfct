<?php

use App\Enums\ArtifactType;
use App\Models\ArtifactTypeAssignment;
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

test('patch mode preserves entrypoint override, ignores null title/description, keeps inferred type, and counts remove-only patches toward daily limit', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-685-regressions']);
    $token = remoteMcpToken($team);

    ArtifactTypeAssignment::query()->create([
        'team_id' => $team->id,
        'artifact_id' => PATCH_ARTIFACT_ID,
        'artifact_type' => ArtifactType::Dashboard,
        'declared' => false,
    ]);

    $version = 1;
    Http::fake([
        'worker.test/v1/artifacts/'.PATCH_ARTIFACT_ID => function () use (&$version) {
            return Http::response([
                'id' => PATCH_ARTIFACT_ID, 'version' => $version, 'sharing' => 'team', 'tier' => 'secure', 'title' => 'Sales dashboard',
            ]);
        },
        'worker.test/v1/artifacts/'.PATCH_ARTIFACT_ID.'/versions' => function () use (&$version) {
            $version++;

            return Http::response([
                'id' => PATCH_ARTIFACT_ID, 'version' => $version, 'tier' => 'secure', 'sharing' => 'team', 'title' => 'Sales dashboard',
                'url' => 'https://worker.test/p/'.PATCH_ARTIFACT_ID.'/', 'missing_files' => [],
            ], 201);
        },
    ]);

    // 1. Patch with explicit entrypoint + null title/description preserves metadata and forwards entrypoint.
    $first = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'artifact_id' => PATCH_ARTIFACT_ID,
                'base_version' => 1,
                'mode' => 'patch',
                'entrypoint' => 'report.html',
                'title' => null,
                'description' => null,
                'files' => [['path' => 'data.json', 'content' => '{"v":2}']],
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', false);

    expect($first->json('result.structuredContent.artifact_type'))->toBe('dashboard')
        ->and($first->json('result.structuredContent.title'))->toBe('Sales dashboard');

    Http::assertSent(fn (Request $req): bool => str_ends_with($req->url(), '/versions')
        && $req['manifest']['entrypoint'] === 'report.html'
        && ! array_key_exists('title', $req->data())
        && ! array_key_exists('description', $req->data()));

    // 2. Two remove-only patches both count toward the daily publish limit (cap=3 -> 4th call blocked).
    config(['billing.plans.free.daily_publish.per_workspace' => 3, 'billing.plans.free.daily_publish.per_user' => 3]);
    foreach ([2, 3] as $idx => $base) {
        test()->withToken($token)->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => $idx + 2, 'method' => 'tools/call',
            'params' => [
                'name' => 'deploy_artifact',
                'arguments' => [
                    'artifact_id' => PATCH_ARTIFACT_ID,
                    'base_version' => $base,
                    'mode' => 'patch',
                    'remove' => ["stale-{$base}.json"],
                ],
            ],
        ])->assertOk()->assertJsonPath('result.isError', false);
    }

    $blocked = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 99, 'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'artifact_id' => PATCH_ARTIFACT_ID,
                'base_version' => 4,
                'mode' => 'patch',
                'remove' => ['stale-4.json'],
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($blocked->json('result.content.0._meta.artfct.errorCode'))->toBe('quota_exceeded');
});

test('deploy_artifact maps upload 409 stale_base to stale_base when base_version was given and retryable version_conflict otherwise', function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $team = Team::factory()->create(['slug' => 'rub-685-upload409']);
    $token = remoteMcpToken($team);

    Http::fake([
        'worker.test/v1/artifacts/'.PATCH_ARTIFACT_ID => Http::response([
            'id' => PATCH_ARTIFACT_ID, 'version' => 1, 'sharing' => 'team', 'tier' => 'secure', 'title' => 'Dashboard',
        ]),
        'worker.test/v1/artifacts/'.PATCH_ARTIFACT_ID.'/versions' => Http::response([
            'id' => PATCH_ARTIFACT_ID,
            'version' => 2,
            'tier' => 'secure',
            'sharing' => 'team',
            'url' => 'https://artfct.dev/a/'.PATCH_ARTIFACT_ID,
            'missing_files' => [hash('sha256', '{"v":2}')],
        ], 201),
        'worker.test/v1/artifacts/'.PATCH_ARTIFACT_ID.'/files/*' => Http::response([
            'error' => [
                'code' => 'stale_base',
                'message' => 'The artifact is not at the version this publish was built on.',
                'details' => ['base_version' => 1, 'live_version' => 3],
            ],
        ], 409),
    ]);

    $withBase = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'artifact_id' => PATCH_ARTIFACT_ID,
                'base_version' => 1,
                'mode' => 'patch',
                'files' => [['path' => 'data.json', 'content' => '{"v":2}']],
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($withBase->json('result.content.0._meta.artfct.errorCode'))->toBe('stale_base')
        ->and($withBase->json('result.structuredContent.live_version'))->toBe(3);

    $withoutBase = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'artifact_id' => PATCH_ARTIFACT_ID,
                'mode' => 'patch',
                'files' => [['path' => 'data.json', 'content' => '{"v":2}']],
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($withoutBase->json('result.content.0._meta.artfct.errorCode'))->toBe('version_conflict')
        ->and($withoutBase->json('result.structuredContent.retryable'))->toBeTrue();

    Http::assertSent(fn (Request $req): bool => $req->method() === 'PUT'
        && str_contains($req->url(), '/files/'.hash('sha256', '{"v":2}').'?version=2'));
});
