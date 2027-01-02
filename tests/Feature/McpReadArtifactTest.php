<?php

use App\Contracts\ArtifactContentSource;
use App\Enums\TeamRole;
use App\Mcp\Servers\ArtfctServer;
use App\Mcp\Tools\ReadArtifactTool;
use App\Models\ArtifactIndexEntry;
use App\Models\ArtifactIndexingFailure;
use App\Models\Team;
use App\Services\Artifacts\FakeArtifactContentSource;
use App\Services\Auth\OrgJwtService;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server\Transport\FakeTransporter;

/*
 * RUB-443 item 1: `read_artifact` returns the indexed, extracted text of one
 * artifact in bounded pages, marked untrusted. Authorization is the Worker's
 * (called with the caller's own token), so an artifact the caller cannot see
 * reads as not found before any text is touched.
 */

const READ_ARTIFACT_ID = 'abc123def4567';

/** Call `read_artifact` through the hosted MCP server. */
function callReadArtifact(string $token, array $arguments): TestResponse
{
    return test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'read_artifact', 'arguments' => $arguments],
    ]);
}

/** Index text for an artifact in a team and fake the Worker's metadata answer. */
function readArtifactFixture(Team $team, string $text, array $entry = [], int $workerStatus = 200, array $worker = []): void
{
    config(['services.worker.base_url' => 'https://worker.test', 'indexing.enabled' => true]);
    ArtifactIndexEntry::factory()->create(array_merge([
        'team_id' => $team->id,
        'artifact_id' => READ_ARTIFACT_ID,
        'extracted_text' => $text,
        'title' => 'Migration plan',
        'headings' => ['Overview'],
        'version' => 3,
    ], $entry));
    Http::fake(['worker.test/v1/artifacts/*' => Http::response([
        'id' => READ_ARTIFACT_ID,
        'title' => 'Migration plan',
        'version' => 3,
        'provenance' => ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null],
        ...$worker,
    ], $workerStatus)]);
}

test('read_artifact returns untrusted-marked text with a locator', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-read']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'The cutover happens on Friday.');

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])
        ->assertOk()
        ->assertJsonPath('result.isError', false);

    $content = $response->json('result.structuredContent');
    expect($content['content']['untrusted'])->toBeTrue()
        ->and($content['content']['text'])->toBe('The cutover happens on Friday.')
        ->and($content['content']['notice'])->not->toBeEmpty()
        ->and($content['indexed_version'])->toBe(3)
        ->and($content['current_version'])->toBe(3)
        ->and($content['stale'])->toBeFalse()
        ->and($content['title'])->toBe('Migration plan')
        ->and($content['locator'])->toBe(['offset' => 0, 'end_offset' => 30, 'total_characters' => 30])
        ->and($content['next_offset'])->toBeNull();
});

test('read_artifact pages with a next offset and never exceeds the per-call cap', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-paging']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, str_repeat('a', 20000));

    $first = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'limit' => 8000])
        ->assertOk()->json('result.structuredContent');

    expect(mb_strlen($first['content']['text']))->toBe(ReadArtifactTool::MAX_LIMIT)
        ->and($first['next_offset'])->toBe(8000);

    $last = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'offset' => 16000, 'limit' => 8000])
        ->assertOk()->json('result.structuredContent');

    expect(mb_strlen($last['content']['text']))->toBe(4000)
        ->and($last['next_offset'])->toBeNull();

    callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'limit' => 8001])
        ->assertOk()
        ->assertJsonPath('result.isError', true);
});

test('read_artifact defaults to a bounded page', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-default']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, str_repeat('b', 10000));

    $page = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect(mb_strlen($page['content']['text']))->toBe(ReadArtifactTool::DEFAULT_LIMIT)
        ->and($page['next_offset'])->toBe(ReadArtifactTool::DEFAULT_LIMIT);
});

test('read_artifact reads an artifact the Worker hides as not found without touching text', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-hidden']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'secret text', workerStatus: 404);

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])
        ->assertOk()
        ->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('artifact_not_found')
        ->and($response->getContent())->not->toContain('secret text');
});

test('read_artifact never serves another workspace\'s indexed text', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-own']);
    $other = Team::factory()->create(['slug' => 'rub-443-other']);
    $token = remoteMcpToken($team);
    readArtifactFixture($other, 'other workspace text');

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk();

    expect($response->json('result.isError'))->toBeTrue()
        ->and($response->json('result.content.0._meta.artfct.errorCode'))->toBe('content_not_indexed')
        ->and($response->getContent())->not->toContain('other workspace text');
});

test('read_artifact reports a version that was not indexed', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-version']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'text');

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'version' => 2])->assertOk();

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('version_not_indexed');
});

test('read_artifact forwards the caller token to the Worker', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-token']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'text');

    callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk();

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer '.$token)
        && str_ends_with($request->url(), '/v1/artifacts/'.READ_ARTIFACT_ID));
});

test('read_artifact serves the live version when the index lags', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-stale']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'version one text', ['version' => 1], worker: ['version' => 3]);
    app(ArtifactContentSource::class)->seed('rub-443-stale', READ_ARTIFACT_ID, '<!doctype html><html><head><title>Migration plan</title></head><body><h1>Migration plan</h1><p>Version three text with enough visible words to skip the render pass entirely here.</p></body></html>', ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 3);

    $content = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($content['content']['text'])->toContain('Version three text')
        ->and($content['indexed_version'])->toBe(3)
        ->and($content['current_version'])->toBe(3)
        ->and($content['stale'])->toBeFalse();

    $explicit = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'version' => 3])->assertOk()->json('result.structuredContent');
    expect($explicit['content']['text'])->toContain('Version three text')
        ->and($explicit['indexed_version'])->toBe(3);
});

test('read_artifact returns the current version after a design system update', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-design']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'Ink is our only accent.', ['version' => 1], worker: ['version' => 2]);

    $v2Html = '<!doctype html><html><head><title>Sample design system</title></head><body><h1>Sample design system</h1><p>Ink is our only accent. Paper joins it in version two with expanded tokens.</p></body></html>';
    app(ArtifactContentSource::class)->seed('rub-591-design', READ_ARTIFACT_ID, $v2Html, ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2);

    $content = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($content['content']['text'])->toContain('Paper joins it in version two')
        ->and($content['indexed_version'])->toBe(2)
        ->and($content['current_version'])->toBe(2)
        ->and($content['stale'])->toBeFalse();

    $v1 = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'version' => 1])->assertOk()->json('result.structuredContent');
    expect($v1['content']['text'])->toBe('Ink is our only accent.')
        ->and($v1['indexed_version'])->toBe(1)
        ->and($v1['stale'])->toBeTrue();
});

test('read_artifact refuses private live text to a caller who cannot view it', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-private-live']);
    $owner = memberOfTeam($team, TeamRole::Member);
    $token = remoteMcpToken($team, TeamRole::Member);
    readArtifactFixture($team, 'old indexed text stays hidden', ['version' => 1], worker: ['version' => 2]);
    app(ArtifactContentSource::class)->seed('rub-591-private-live', READ_ARTIFACT_ID, '<!doctype html><html><head><title>Private plan</title></head><body><h1>Private plan</h1><p>Private live text with enough visible words to skip the render pass entirely here.</p></body></html>', ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2, sharing: 'private', ownerUserId: (string) $owner->id);

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk();

    expect($response->json('result.isError'))->toBeTrue()
        ->and($response->json('result.content.0._meta.artfct.errorCode'))->toBe('artifact_not_found')
        ->and($response->getContent())->not->toContain('old indexed text')
        ->and($response->getContent())->not->toContain('Private live text');
});

test('read_artifact serves private live text to the owning member', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-private-owner']);
    $owner = memberOfTeam($team, TeamRole::Member);
    configureSigning(testSigningKey());
    $token = OrgJwtService::default()->mint($team, $owner, TeamRole::Member)['token'];
    readArtifactFixture($team, 'old indexed text', ['version' => 1], worker: ['version' => 2]);
    app(ArtifactContentSource::class)->seed('rub-591-private-owner', READ_ARTIFACT_ID, '<!doctype html><html><head><title>Private plan</title></head><body><h1>Private plan</h1><p>Private live text with enough visible words to skip the render pass entirely here.</p></body></html>', ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2, sharing: 'private', ownerUserId: (string) $owner->id);

    $content = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($content['content']['text'])->toContain('Private live text')
        ->and($content['indexed_version'])->toBe(2)
        ->and($content['stale'])->toBeFalse();
});

test('read_artifact serves private live text to a team admin', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-private-admin']);
    $owner = memberOfTeam($team, TeamRole::Member);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'old indexed text', ['version' => 1], worker: ['version' => 2]);
    app(ArtifactContentSource::class)->seed('rub-591-private-admin', READ_ARTIFACT_ID, '<!doctype html><html><head><title>Private plan</title></head><body><h1>Private plan</h1><p>Private live text with enough visible words to skip the render pass entirely here.</p></body></html>', ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2, sharing: 'private', ownerUserId: (string) $owner->id);

    $content = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($content['content']['text'])->toContain('Private live text')
        ->and($content['indexed_version'])->toBe(2)
        ->and($content['stale'])->toBeFalse();
});

test('read_artifact fails closed when the live fetch reports no sharing', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-sharing-change']);
    $token = remoteMcpToken($team, TeamRole::Member);
    readArtifactFixture($team, 'old indexed text stays hidden', ['version' => 1], worker: ['version' => 2]);
    // The metadata read came back readable, but by content-fetch time the
    // artifact reports no sharing or owner: fail closed, leak nothing.
    app()->instance(ArtifactContentSource::class, new class implements ArtifactContentSource
    {
        public function fetch(string $orgSlug, string $artifactId, ?int $timeoutSeconds = null): ?array
        {
            return [
                'html' => '<!doctype html><html><body><p>Changed live text with enough visible words to skip the render pass entirely here.</p></body></html>',
                'content_type' => 'text/html',
                'tier' => 'secure',
                'sharing' => null,
                'owner_user_id' => null,
                'version' => 2,
                'entrypoint' => 'index.html',
                'files' => null,
                'provenance' => ['agent' => null, 'repo_url' => null, 'commit_sha' => null],
            ];
        }

        public function fetchVersion(string $orgSlug, string $artifactId, int $version, ?int $timeoutSeconds = null): ?string
        {
            return null;
        }
    });

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk();

    expect($response->json('result.isError'))->toBeTrue()
        ->and($response->json('result.content.0._meta.artfct.errorCode'))->toBe('artifact_not_found')
        ->and($response->getContent())->not->toContain('old indexed text')
        ->and($response->getContent())->not->toContain('Changed live text');
});

test('read_artifact falls back to indexed text when a publish lands mid-read', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-midread']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'version one text', ['version' => 1], worker: ['version' => 2]);
    app(ArtifactContentSource::class)->seed('rub-591-midread', READ_ARTIFACT_ID, '<!doctype html><html><head><title>Migration plan</title></head><body><h1>Migration plan</h1><p>Version three text with enough visible words to skip the render pass entirely here.</p></body></html>', ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 3);

    $content = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($content['content']['text'])->toBe('version one text')
        ->and($content['indexed_version'])->toBe(1)
        ->and($content['current_version'])->toBe(2)
        ->and($content['stale'])->toBeTrue();
});

test('read_artifact falls back to indexed text when the live page needs a render pass', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-shell']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'version one text', ['version' => 1], worker: ['version' => 2]);
    app(ArtifactContentSource::class)->seed('rub-591-shell', READ_ARTIFACT_ID, '<!doctype html><html><head><title>App</title></head><body><div id="root"></div><script src="/assets/app.js"></script></body></html>', ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2);

    $content = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($content['content']['text'])->toBe('version one text')
        ->and($content['indexed_version'])->toBe(1)
        ->and($content['current_version'])->toBe(2)
        ->and($content['stale'])->toBeTrue();
});

test('read_artifact falls back to indexed text when the live fetch throws', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-throw']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'version one text', ['version' => 1], worker: ['version' => 2]);
    app()->instance(ArtifactContentSource::class, new class implements ArtifactContentSource
    {
        public function fetch(string $orgSlug, string $artifactId, ?int $timeoutSeconds = null): ?array
        {
            throw new RuntimeException('Worker down');
        }

        public function fetchVersion(string $orgSlug, string $artifactId, int $version, ?int $timeoutSeconds = null): ?string
        {
            return null;
        }
    });

    $content = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($content['content']['text'])->toBe('version one text')
        ->and($content['indexed_version'])->toBe(1)
        ->and($content['current_version'])->toBe(2)
        ->and($content['stale'])->toBeTrue();
});

test('read_artifact falls back to indexed text when the live page is oversized', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-oversize']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'version one text', ['version' => 1], worker: ['version' => 2]);
    $big = '<p>'.str_repeat('lorem ipsum dolor sit amet ', 100000).'</p>';
    app(ArtifactContentSource::class)->seed('rub-591-oversize', READ_ARTIFACT_ID, $big, ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2);

    $content = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($content['content']['text'])->toBe('version one text')
        ->and($content['indexed_version'])->toBe(1)
        ->and($content['current_version'])->toBe(2)
        ->and($content['stale'])->toBeTrue();
});

test('read_artifact bounds the live fetch below the indexer timeout', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-timeout']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'version one text', ['version' => 1], worker: ['version' => 2]);
    $spy = new class implements ArtifactContentSource
    {
        /** @var list<array{string, string, ?int}> */
        public array $calls = [];

        public function fetch(string $orgSlug, string $artifactId, ?int $timeoutSeconds = null): ?array
        {
            $this->calls[] = [$orgSlug, $artifactId, $timeoutSeconds];

            return null;
        }

        public function fetchVersion(string $orgSlug, string $artifactId, int $version, ?int $timeoutSeconds = null): ?string
        {
            return null;
        }
    };
    app()->instance(ArtifactContentSource::class, $spy);

    callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk();

    expect($spy->calls)->toHaveCount(1)
        ->and($spy->calls[0][2])->not->toBeNull()
        ->and($spy->calls[0][2])->toBeLessThan(15);
});

test('read_artifact refuses a version request when the indexed version is unknown', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-unknown-version']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'text', ['version' => null]);

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'version' => 3])->assertOk();

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('version_not_indexed');
});

test('read_artifact treats a revoked artifact and a forbidden one as not found', function (int $status, array $worker) {
    $team = Team::factory()->create(['slug' => 'rub-443-revoked-'.$status]);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'revoked text', workerStatus: $status, worker: $worker);

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk();

    expect($response->json('result.isError'))->toBeTrue()
        ->and($response->json('result.content.0._meta.artfct.errorCode'))->toBe('artifact_not_found')
        ->and($response->getContent())->not->toContain('revoked text');
})->with([
    'revoked (the Worker answers 404)' => [404, []],
    'forbidden' => [403, []],
]);

test('read_artifact does not invite a retry for a dead-lettered artifact', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-dead']);
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test', 'indexing.enabled' => true]);
    Http::fake(['worker.test/v1/artifacts/*' => Http::response(['id' => READ_ARTIFACT_ID, 'version' => 1])]);
    ArtifactIndexingFailure::query()->create([
        'team_id' => $team->id,
        'artifact_id' => READ_ARTIFACT_ID,
        'attempts' => 3,
        'reason' => 'render timeout',
        'failed_at' => now(),
    ]);

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk();

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('content_not_available')
        ->and($response->json('result.content.0._meta.artfct.retryable'))->toBeFalse();
});

test('read_artifact says reading is not enabled when indexing is off', function () {
    $team = Team::factory()->create(['slug' => 'rub-443-off']);
    $token = remoteMcpToken($team);
    config(['indexing.enabled' => false]);

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk();

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('search_not_configured');
});

test('read_artifact returns headings provenance and strips a duplicated title', function () {
    $team = Team::factory()->create(['slug' => 'rub-515-read-meta']);
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test', 'indexing.enabled' => true]);
    ArtifactIndexEntry::factory()->create([
        'team_id' => $team->id,
        'artifact_id' => READ_ARTIFACT_ID,
        'extracted_text' => 'Migration plan The cutover happens on Friday.',
        'title' => 'Migration plan',
        'headings' => ['Overview', 'Timeline'],
        'version' => 3,
    ]);
    // Worker metadata omits provenance; fall back to the version record.
    // Exact URL stubs must not use a prefix that also matches /versions/N.
    Http::fake(function (Request $request) {
        $url = $request->url();
        if (str_ends_with($url, '/versions/3')) {
            return Http::response([
                'version' => 3,
                'agent' => 'claude-code',
                'title' => 'Migration plan',
                'created_at' => '2026-10-01T00:00:00Z',
                'created_by' => 'user_1',
                'current' => true,
                'restored_from' => null,
                'description' => null,
                'content_hash' => str_repeat('a', 64),
            ], 200);
        }

        if (str_ends_with($url, '/v1/artifacts/'.READ_ARTIFACT_ID)) {
            return Http::response([
                'id' => READ_ARTIFACT_ID,
                'title' => 'Migration plan',
                'version' => 3,
            ], 200);
        }

        return Http::response(['error' => 'unexpected'], 500);
    });

    $content = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($content['headings'])->toBe(['Overview', 'Timeline'])
        ->and($content['provenance']['agent'])->toBe('claude-code')
        ->and($content['title'])->toBe('Migration plan')
        ->and($content['content']['text'])->toBe('The cutover happens on Friday.')
        ->and($content['content']['text'])->not->toStartWith('Migration plan');
});

test('read_artifact documents the live current-version path and the served version', function () {
    $server = app(ArtfctServer::class, ['transport' => new FakeTransporter]);
    $server->start();
    $tool = $server->createContext()->tools()->first(fn ($tool): bool => $tool->name() === 'read_artifact')->toArray();

    expect($tool['description'])->toContain('reads the current version')
        ->and($tool['description'])->toContain('indexed_version names the version the returned text came from')
        ->and(json_encode($tool['inputSchema']))->toContain('older versions are not available');
});

test('read_artifact prefers the live Worker title over the stale indexed title', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-live-title']);
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test', 'indexing.enabled' => true]);
    ArtifactIndexEntry::factory()->create([
        'team_id' => $team->id,
        'artifact_id' => READ_ARTIFACT_ID,
        'extracted_text' => 'old indexed text',
        'title' => 'Stale indexed title',
        'headings' => ['Old'],
        'version' => 1,
    ]);
    Http::fake(['worker.test/v1/artifacts/*' => Http::response([
        'id' => READ_ARTIFACT_ID,
        'title' => 'Current Worker title',
        'version' => 2,
        'provenance' => ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null],
    ], 200)]);
    // Markdown with no heading: extraction succeeds but reports no title.
    app(ArtifactContentSource::class)->seed('rub-591-live-title', READ_ARTIFACT_ID, 'Version two text with enough visible words to skip the render pass entirely here, and no heading at all.', ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2);

    $content = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($content['indexed_version'])->toBe(2)
        ->and($content['title'])->toBe('Current Worker title');
});

test('read_artifact serves every page of a lagging read from one live fetch', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-pages']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'version one text', ['version' => 1], worker: ['version' => 2]);
    $fake = app(ArtifactContentSource::class);
    $fake->seed('rub-591-pages', READ_ARTIFACT_ID, '<!doctype html><html><head><title>Migration plan</title></head><body><h1>Migration plan</h1><p>'.str_repeat('Version three text with enough visible words. ', 200).'</p></body></html>', ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2);
    $spy = new class($fake) implements ArtifactContentSource
    {
        public int $calls = 0;

        public function __construct(private readonly FakeArtifactContentSource $fake) {}

        public function fetch(string $orgSlug, string $artifactId, ?int $timeoutSeconds = null): ?array
        {
            $this->calls++;

            return $this->fake->fetch($orgSlug, $artifactId, $timeoutSeconds);
        }

        public function fetchVersion(string $orgSlug, string $artifactId, int $version, ?int $timeoutSeconds = null): ?string
        {
            return $this->fake->fetchVersion($orgSlug, $artifactId, $version, $timeoutSeconds);
        }
    };
    app()->instance(ArtifactContentSource::class, $spy);

    $first = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'limit' => 100])->assertOk()->json('result.structuredContent');
    expect($first['indexed_version'])->toBe(2)->and($first['stale'])->toBeFalse();
    $second = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'offset' => $first['locator']['end_offset'], 'limit' => 100])->assertOk()->json('result.structuredContent');
    $full = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'limit' => 8000])->assertOk()->json('result.structuredContent');

    expect($spy->calls)->toBe(1)
        ->and($second['indexed_version'])->toBe(2)
        ->and($second['stale'])->toBeFalse()
        ->and($second['locator']['offset'])->toBe($first['locator']['end_offset'])
        ->and($first['content']['text'].$second['content']['text'])->toBe(mb_substr($full['content']['text'], 0, 200));
});
test('read_artifact rechecks sharing when serving a cached live read', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-recache']);
    $owner = memberOfTeam($team, TeamRole::Member);
    $member = memberOfTeam($team, TeamRole::Member);
    configureSigning(testSigningKey());
    $memberToken = OrgJwtService::default()->mint($team, $member, TeamRole::Member)['token'];
    $ownerToken = OrgJwtService::default()->mint($team, $owner, TeamRole::Member)['token'];
    config(['services.worker.base_url' => 'https://worker.test', 'indexing.enabled' => true]);
    ArtifactIndexEntry::factory()->create([
        'team_id' => $team->id,
        'artifact_id' => READ_ARTIFACT_ID,
        'extracted_text' => 'old indexed text stays hidden',
        'title' => 'Migration plan',
        'headings' => ['Overview'],
        'version' => 1,
    ]);
    $meta = [
        'id' => READ_ARTIFACT_ID,
        'title' => 'Migration plan',
        'version' => 2,
        'sharing' => 'team',
        'owner_user_id' => (string) $owner->id,
        'provenance' => ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null],
    ];
    Http::fake(['worker.test/v1/artifacts/*' => function () use (&$meta) {
        return Http::response($meta, 200);
    }]);
    $fake = app(ArtifactContentSource::class);
    $liveHtml = '<!doctype html><html><head><title>Migration plan</title></head><body><h1>Migration plan</h1><p>Private live text with enough visible words to skip the render pass entirely here.</p></body></html>';
    $fake->seed('rub-591-recache', READ_ARTIFACT_ID, $liveHtml, ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2, sharing: 'team', ownerUserId: (string) $owner->id);
    $spy = new class($fake) implements ArtifactContentSource
    {
        public int $calls = 0;

        public function __construct(private readonly FakeArtifactContentSource $fake) {}

        public function fetch(string $orgSlug, string $artifactId, ?int $timeoutSeconds = null): ?array
        {
            $this->calls++;

            return $this->fake->fetch($orgSlug, $artifactId, $timeoutSeconds);
        }

        public function fetchVersion(string $orgSlug, string $artifactId, int $version, ?int $timeoutSeconds = null): ?string
        {
            return $this->fake->fetchVersion($orgSlug, $artifactId, $version, $timeoutSeconds);
        }
    };
    app()->instance(ArtifactContentSource::class, $spy);

    // Populates the live cache while the artifact is team-shared.
    $first = callReadArtifact($memberToken, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');
    expect($first['content']['text'])->toContain('Private live text');

    // Sharing flips to private after the entry is cached. The metadata read
    // still answers 200 here so the tool's own recheck is what must refuse.
    $fake->seed('rub-591-recache', READ_ARTIFACT_ID, $liveHtml, ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2, sharing: 'private', ownerUserId: (string) $owner->id);
    $meta['sharing'] = 'private';

    $denied = callReadArtifact($memberToken, ['id' => READ_ARTIFACT_ID])->assertOk();
    expect($denied->json('result.isError'))->toBeTrue()
        ->and($denied->json('result.content.0._meta.artfct.errorCode'))->toBe('artifact_not_found')
        ->and($denied->getContent())->not->toContain('Private live text')
        ->and($denied->getContent())->not->toContain('old indexed text');

    // The owner still reads the cached text without another fetch.
    $cached = callReadArtifact($ownerToken, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');
    expect($cached['content']['text'])->toContain('Private live text')
        ->and($spy->calls)->toBe(1);
});

test('read_artifact caches a negative live outcome while the index lags', function () {
    $team = Team::factory()->create(['slug' => 'rub-591-negshell']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'version one text', ['version' => 1], worker: ['version' => 2]);
    $fake = app(ArtifactContentSource::class);
    $fake->seed('rub-591-negshell', READ_ARTIFACT_ID, '<!doctype html><html><head><title>App</title></head><body><div id="root"></div><script src="/assets/app.js"></script></body></html>', ['agent' => 'claude-code', 'repo_url' => null, 'commit_sha' => null], version: 2);
    $spy = new class($fake) implements ArtifactContentSource
    {
        public int $calls = 0;

        public function __construct(private readonly FakeArtifactContentSource $fake) {}

        public function fetch(string $orgSlug, string $artifactId, ?int $timeoutSeconds = null): ?array
        {
            $this->calls++;

            return $this->fake->fetch($orgSlug, $artifactId, $timeoutSeconds);
        }

        public function fetchVersion(string $orgSlug, string $artifactId, int $version, ?int $timeoutSeconds = null): ?string
        {
            return $this->fake->fetchVersion($orgSlug, $artifactId, $version, $timeoutSeconds);
        }
    };
    app()->instance(ArtifactContentSource::class, $spy);

    $first = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');
    $second = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])->assertOk()->json('result.structuredContent');

    expect($first['content']['text'])->toBe('version one text')
        ->and($first['stale'])->toBeTrue()
        ->and($second['content']['text'])->toBe('version one text')
        ->and($spy->calls)->toBe(1);
});

test('read_artifact surfaces database collections and sibling json/csv data files on text and source reads', function () {
    $team = Team::factory()->create(['slug' => 'rub-678-hints']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'Loading...', worker: [
        'database' => ['collections' => ['parts' => ['index' => 'kind']]],
        'files' => ['index.html', 'app.js', 'data.json', 'metrics.csv', 'styles.css'],
    ]);

    $textResponse = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');

    expect($textResponse['database'])->toBe(['collections' => ['parts' => ['index' => 'kind']]])
        ->and($textResponse['data_files'])->toBe(['data.json', 'metrics.csv'])
        ->and($textResponse['data_files_total'])->toBe(2);

    Http::swap(new Factory);
    Http::fake(['worker.test/v1/artifacts/*/source*' => Http::response([
        'id' => READ_ARTIFACT_ID,
        'version' => 3,
        'current_version' => 3,
        'title' => 'Dashboard',
        'entrypoint' => 'index.html',
        'path' => 'index.html',
        'content_type' => 'text/html',
        'sha256' => hash('sha256', '<h1>Hi</h1>'),
        'size_bytes' => 11,
        'content' => '<h1>Hi</h1>',
        'database' => ['collections' => ['parts' => ['index' => 'kind']]],
        'files' => [
            ['path' => 'index.html', 'sha256' => str_repeat('a', 64), 'content_type' => 'text/html', 'size_bytes' => 11],
            ['path' => 'data.json', 'sha256' => str_repeat('b', 64), 'content_type' => 'application/json', 'size_bytes' => 24],
            ['path' => 'export.CSV', 'sha256' => str_repeat('c', 64), 'content_type' => 'text/csv', 'size_bytes' => 12],
        ],
    ])]);

    $sourceResponse = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'format' => 'source'])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');

    expect($sourceResponse['database'])->toBe(['collections' => ['parts' => ['index' => 'kind']]])
        ->and($sourceResponse['data_files'])->toBe(['data.json', 'export.CSV'])
        ->and($sourceResponse['data_files_total'])->toBe(2);
});

test('read_artifact caps data_files and reports data_files_total on large bundles', function () {
    $team = Team::factory()->create(['slug' => 'rub-678-capped']);
    $token = remoteMcpToken($team);
    $shards = array_map(fn (int $i): string => sprintf('shards/part-%03d.json', $i), range(1, 50));
    readArtifactFixture($team, 'Sharded report text.', worker: [
        'files' => ['index.html', ...$shards],
    ]);

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID, 'limit' => 50])
        ->assertOk()
        ->json('result.structuredContent');

    expect($response['data_files'])->toHaveCount(20)
        ->and($response['data_files'][0])->toBe('shards/part-001.json')
        ->and($response['data_files_total'])->toBe(50);
});

test('read_artifact returns null database and empty data_files for plain static artifacts', function () {
    $team = Team::factory()->create(['slug' => 'rub-678-plain']);
    $token = remoteMcpToken($team);
    readArtifactFixture($team, 'Plain memo.');

    $response = callReadArtifact($token, ['id' => READ_ARTIFACT_ID])
        ->assertOk()
        ->json('result.structuredContent');

    expect($response['database'])->toBeNull()
        ->and($response['data_files'])->toBe([])
        ->and($response['data_files_total'])->toBe(0);
});
