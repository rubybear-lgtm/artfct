<?php

use App\Models\ArtifactTypeAssignment;
use App\Models\Team;
use App\Services\Billing\FakeUsage;
use App\Services\Billing\UsageContract;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);
});

test('an ambiguous create failure is not automatically repeated and exposes safe diagnostics', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    Http::fake(['worker.test/v1/artifacts' => Http::response([
        'error' => ['code' => 'internal_error', 'message' => 'private engine details'],
    ], 500, ['CF-Ray' => '1234567890abcdef-DEN'])]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'html' => '<p>Small private probe</p>', 'sharing' => 'private',
        ]],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.structuredContent.code'))->toBe('upstream_unavailable')
        ->and($response->json('result.structuredContent.retryable'))->toBeTrue()
        ->and($response->json('result.structuredContent.next_action'))->toBe('list_artifacts')
        ->and($response->json('result.structuredContent.phase'))->toBe('create')
        ->and($response->json('result.structuredContent.worker_status'))->toBe(500)
        ->and($response->json('result.structuredContent.worker_code'))->toBe('internal_error')
        ->and($response->json('result.structuredContent.worker_ray_id'))->toBe('1234567890abcdef-DEN');
    $reference = $response->json('result.structuredContent.reference_id');
    expect($reference)->toBeString()->not->toBeEmpty()
        ->and($response->getContent())->not->toContain('private engine details')
        ->and(ArtifactTypeAssignment::query()->where('team_id', $team->id)->exists())->toBeFalse();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->header('X-Artfct-Reference-Id') === [$reference]);
});

test('an explicit create contention refusal can be retried without duplicating a reservation', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    $id = 'rub710smoke01';
    Http::fake([
        'worker.test/v1/artifacts' => Http::sequence()
            ->push(['error' => ['code' => 'internal_error', 'details' => ['retryable' => true]]], 503)
            ->push(['id' => $id, 'version' => 1, 'tier' => 'secure', 'sharing' => 'private', 'url' => 'https://worker.test/p/'.$id, 'missing_files' => []], 201),
    ]);

    test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'deploy_artifact', 'arguments' => [
            'html' => '<p>Small private probe</p>', 'sharing' => 'private',
        ]],
    ])->assertOk()->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.id', $id)
        ->assertJsonPath('result.structuredContent.version', 1);

    Http::assertSentCount(2);
    $requests = Http::recorded();
    expect($requests[0][0]->header('X-Artfct-Reference-Id'))->toBe($requests[1][0]->header('X-Artfct-Reference-Id'));
});
