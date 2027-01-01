<?php

use App\Contracts\ArtifactDirectory;
use App\Contracts\UsageContract;
use App\Enums\FeatureReleaseState;
use App\Enums\TeamRole;
use App\Mcp\Support\ArtifactGuidance;
use App\Models\FeatureRelease;
use App\Models\Team;
use App\Services\Artifacts\HttpArtifactDirectory;
use App\Services\Billing\FakeUsage;
use App\Services\FeatureFlags;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/*
 * RUB-704: the catalog went from ten templates to seven. These tests use the
 * real catalog, with every feature a template can need released, so a template
 * is missing only when it is not shipped.
 */

const REMOVED_STARTERS = ['flier-starter', 'email-template', 'one-pager-starter'];

function catalogTeam(): Team
{
    foreach (['artifact-templates', 'artifact-db'] as $feature) {
        FeatureRelease::factory()->create(['key' => $feature, 'state' => FeatureReleaseState::Released]);
    }
    app(FeatureFlags::class)->flush();

    return Team::factory()->create(['slug' => 'rub-704']);
}

/** @param  array<string, mixed>  $arguments */
function callCatalogTool(string $token, string $tool, array $arguments = []): TestResponse
{
    return test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => (object) $arguments],
    ])->assertOk();
}

test('list_templates returns exactly the eight shipped templates, all available', function () {
    $templates = callCatalogTool(remoteMcpToken(catalogTeam()), 'list_templates')
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent.templates');

    expect(array_column($templates, 'key'))->toEqualCanonicalizing([
        'announcements', 'dashboard', 'deck-starter', 'doc-starter', 'handoffs', 'kanban', 'post-starter', 'team-wiki',
    ])->and(array_unique(array_column($templates, 'available')))->toBe([true]);
});

test('no intent recommends or lists a removed starter', function (string $intent) {
    $guidance = callCatalogTool(remoteMcpToken(catalogTeam()), 'get_guidance', ['intent' => $intent])
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');

    expect($guidance['templates'])->toHaveCount(8);
    foreach (REMOVED_STARTERS as $key) {
        expect((string) json_encode($guidance))->not->toContain($key);
    }
})->with(ArtifactGuidance::INTENTS);

test('no guidance topic names a removed starter', function (string $topic) {
    foreach (REMOVED_STARTERS as $key) {
        expect(ArtifactGuidance::topic($topic)['text'])->not->toContain($key);
    }
})->with(ArtifactGuidance::TOPICS);

test('pulling a removed starter says it was not found and creates nothing', function (string $key) {
    $token = remoteMcpToken(catalogTeam());
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake();

    $response = callCatalogTool($token, 'pull_template', ['template' => $key])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.structuredContent.code', 'template_not_found')
        ->assertJsonPath('result.structuredContent.next_action', 'list_templates');

    expect($response->json('result.content.0.text'))->toContain("There is no template [{$key}]");
    Http::assertNothingSent();
})->with(REMOVED_STARTERS);

test('an artifact pulled from a removed starter still opens in the viewer', function (string $key) {
    configureArtifactLinks();
    $team = catalogTeam();
    $member = memberOfTeam($team, TeamRole::Member);

    // The HTTP directory, because the fake one drops the template source.
    configureSigning(testSigningKey());
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->instance(ArtifactDirectory::class, HttpArtifactDirectory::default());
    $artifact = [
        'id' => ARTIFACT_LINK_ID, 'org_id' => $team->slug, 'user_id' => '1', 'title' => 'Spring offer',
        'description' => 'Pulled before the removal.', 'content_hash' => md5($key), 'revoked_at' => null,
        'created_at' => now()->subMonth()->toIso8601String(), 'sharing' => 'team', 'version' => 1,
        'provenance' => ['agent' => 'cursor', 'tool' => 'pull_template', 'source_path' => "template:{$key}@1"],
    ];
    Http::fake([
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID => Http::response($artifact),
        'worker.test/v1/artifacts/'.ARTIFACT_LINK_ID.'/versions' => Http::response(['versions' => []]),
    ]);

    test()->actingAs($member)->get('/a/'.ARTIFACT_LINK_ID)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('artifacts/show')
            ->where('artifact.title', 'Spring offer')
            ->where('frameUrl', fn (string $url): bool => str_contains($url, '/p/'.ARTIFACT_LINK_ID.'/')));
})->with(REMOVED_STARTERS);

test('a one-pager pulled before the removal can still be read, edited and have its fields changed', function () {
    configureArtifactLinks();
    $token = remoteMcpToken(catalogTeam());
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);

    $file = fn (string $content): array => [
        'path' => 'index.html', 'sha256' => hash('sha256', $content),
        'content_type' => 'text/html', 'size_bytes' => strlen($content),
    ];
    $before = '<h1 data-tweak="customer_name">Customer</h1>';
    $after = '<h1 data-tweak="customer_name">Client</h1>';
    $shared = ['id' => ARTIFACT_LINK_ID, 'title' => 'Spring offer', 'entrypoint' => 'index.html'];

    Http::fake([
        'worker.test/v1/artifacts/*/source*' => Http::response([
            ...$shared, ...$file($before), 'version' => 1, 'current_version' => 1,
            'files' => [$file($before)], 'content' => $before,
            'database' => ['collections' => ['tweaks' => ['index' => 'customer_name']]],
        ]),
        'worker.test/v1/artifacts/*/edits' => Http::response([
            ...$shared, 'version' => 2, 'changed' => true, 'tier' => 'secure', 'sharing' => 'team',
            'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID.'/', 'files' => [$file($after)],
            'path' => 'index.html', 'content' => $after,
        ], 201),
        'worker.test/v1/artifacts/*/db/tweaks/fields*' => Http::response([
            'id' => 'fields', 'collection' => 'tweaks', 'version' => 2, 'updated_at' => 'now',
        ]),
    ]);

    callCatalogTool($token, 'read_artifact', ['id' => ARTIFACT_LINK_ID, 'format' => 'source'])
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.content.text', $before);
    callCatalogTool($token, 'edit_artifact', [
        'artifact_id' => ARTIFACT_LINK_ID, 'base_version' => 1,
        'edits' => [['old_text' => 'Customer', 'new_text' => 'Client']],
    ])->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.version', 2);
    callCatalogTool($token, 'db_set', [
        'id' => ARTIFACT_LINK_ID, 'collection' => 'tweaks', 'doc_id' => 'fields', 'data' => ['customer_name' => 'Acme'],
    ])->assertJsonPath('result.isError', false);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->body() === '{"customer_name":"Acme"}');
});
