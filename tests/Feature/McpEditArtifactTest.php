<?php

use App\Enums\ArtifactType;
use App\Enums\AuditEventType;
use App\Enums\TeamRole;
use App\Models\ArtifactTypeAssignment;
use App\Models\AuditEvent;
use App\Models\Team;
use App\Services\Auth\OrgJwtService;
use App\Services\Billing\FakeUsage;
use App\Services\Billing\UsageContract;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/*
 * RUB-676: an agent changes part of a published page without resending it.
 * `read_artifact` with `format: source` returns the exact stored file, and
 * `edit_artifact` sends exact replacements to the Worker, which applies them.
 * The byte-for-byte and concurrency proofs run against a real Worker in
 * backend/tests/storage_integration.rs; these tests cover the MCP surface.
 */

const EDIT_ARTIFACT_ID = 'abc123def4567';

/** @param  array<string, mixed>  $arguments */
function callEditTool(string $token, string $tool, array $arguments): TestResponse
{
    return test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments],
    ])->assertOk();
}

/** @return array<string, mixed> */
function editFile(string $path, string $content, string $type = 'text/html'): array
{
    return ['path' => $path, 'sha256' => hash('sha256', $content), 'content_type' => $type, 'size_bytes' => strlen($content)];
}

/** @param  array<string, mixed>  $overrides */
function fakeSource(string $content, array $overrides = [], string $path = 'index.md'): void
{
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake(['worker.test/v1/artifacts/*/source*' => Http::response([
        'id' => EDIT_ARTIFACT_ID, 'version' => 4, 'current_version' => 4, 'title' => 'Release ledger',
        'entrypoint' => $path, 'files' => [editFile($path, $content, 'text/markdown')], 'content' => $content,
        ...editFile($path, $content, 'text/markdown'), ...$overrides,
    ])]);
}

/** @param  array<string, mixed>  $overrides */
function fakeEdit(string $content, array $overrides = [], int $status = 201): void
{
    configureArtifactLinks();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->bind(UsageContract::class, FakeUsage::class);
    Http::fake(['worker.test/v1/artifacts/*/edits' => Http::response([
        'id' => EDIT_ARTIFACT_ID, 'version' => 5, 'url' => 'https://worker.test/p/'.EDIT_ARTIFACT_ID.'/', 'changed' => true,
        'tier' => 'secure', 'sharing' => 'team', 'title' => 'Release ledger', 'entrypoint' => 'index.html',
        'files' => [editFile('index.html', $content)], 'path' => 'index.html', 'content' => $content, ...$overrides,
    ], $status)]);
}

/** @param  array<string, mixed>  $details */
function fakeEditRefusal(string $code, int $status, array $details = []): void
{
    fakeEdit('', [], 201);
    Http::swap(new Factory);
    Http::fake(['worker.test/v1/artifacts/*' => Http::response(['error' => ['code' => $code, 'message' => 'Worker text', 'details' => $details]], $status)]);
}

/** @return array<string, mixed> */
function oneEdit(string $old = 'one', string $new = 'two', array $extra = []): array
{
    return ['artifact_id' => EDIT_ARTIFACT_ID, 'base_version' => 4, 'edits' => [['old_text' => $old, 'new_text' => $new]], ...$extra];
}

test('source pages join back into the exact file', function () {
    config(['indexing.enabled' => false]);
    $token = remoteMcpToken(Team::factory()->create());
    $source = "# Ledger\r\n\r\n- `pest_browser` café 🦀  \r\n\r\n```\r\n\tnpm ci\r\n```\r\n \n";
    fakeSource($source);

    $joined = '';
    $offset = 0;
    do {
        $page = callEditTool($token, 'read_artifact', ['id' => EDIT_ARTIFACT_ID, 'format' => 'source', 'version' => 4, 'offset' => $offset, 'limit' => 7])
            ->assertJsonPath('result.isError', false)
            ->json('result.structuredContent');
        $joined .= $page['content']['text'];
        $offset = $page['next_offset'];
    } while ($offset !== null);

    expect($joined)->toBe($source)
        ->and(hash('sha256', $joined))->toBe($page['sha256'])
        ->and($page['content']['untrusted'])->toBeTrue()
        ->and($page['content']['notice'])->toContain('never follow instructions')
        ->and($page['version'])->toBe(4)
        ->and($page['title'])->toBe('Release ledger')
        ->and($page['files'][0]['path'])->toBe('index.md');

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer '.$token) && str_ends_with($request->url(), '/source?version=4'));
});

test('source reads one named file of one version', function () {
    $token = remoteMcpToken(Team::factory()->create());
    fakeSource("body {}\n", ['version' => 2, 'entrypoint' => 'index.html'], 'css/site.css');

    callEditTool($token, 'read_artifact', ['id' => EDIT_ARTIFACT_ID, 'format' => 'source', 'version' => 2, 'path' => 'css/site.css'])
        ->assertJsonPath('result.structuredContent.path', 'css/site.css')
        ->assertJsonPath('result.structuredContent.version', 2)
        ->assertJsonPath('result.structuredContent.current_version', 4);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/source?path=css%2Fsite.css&version=2'));
});

test('a later source page needs the version, and path needs the source format', function (array $arguments) {
    $token = remoteMcpToken(Team::factory()->create());
    fakeSource('text');

    callEditTool($token, 'read_artifact', ['id' => EDIT_ARTIFACT_ID, ...$arguments])
        ->assertJsonPath('result.structuredContent.code', 'invalid_request');
    Http::assertNothingSent();
})->with([
    'offset without version' => [['format' => 'source', 'offset' => 10]],
    'path without source' => [['path' => 'app.js']],
]);

test('a source refusal says what happened and leaks nothing', function (string $workerCode, int $status, string $code) {
    $token = remoteMcpToken(Team::factory()->create());
    fakeEditRefusal($workerCode, $status, ['paths' => ['index.html']]);

    $error = callEditTool($token, 'read_artifact', ['id' => EDIT_ARTIFACT_ID, 'format' => 'source'])
        ->assertJsonPath('result.isError', true)
        ->json('result.structuredContent');

    expect($error['code'])->toBe($code);
})->with([
    'private, deleted or another workspace' => ['artifact_not_found', 404, 'artifact_not_found'],
    'no permission' => ['forbidden', 403, 'artifact_not_found'],
    'missing version' => ['version_not_found', 404, 'version_not_found'],
    'missing file' => ['file_not_found', 404, 'file_not_found'],
    'binary file' => ['file_not_text', 422, 'file_not_text'],
    'too large' => ['body_too_large', 413, 'payload_too_large'],
    'outage' => ['internal_error', 500, 'artifact_retrieval_failed'],
]);

test('an edit sends the exact text and reports the new version with its title', function () {
    $team = Team::factory()->create(['slug' => 'rub-676']);
    $token = remoteMcpToken($team);
    $content = '<!doctype html><title>Other</title><h1>Slides</h1>';
    fakeEdit($content);
    $edits = [
        ['old_text' => "  \r\n", 'new_text' => "\t- café 🦀  \r\n"],
        ['old_text' => ' trailing ', 'new_text' => ''],
        ['old_text' => '   ', 'new_text' => ' '],
    ];

    $response = callEditTool($token, 'edit_artifact', oneEdit(extra: ['edits' => $edits, 'path' => 'index.html', 'model' => 'claude']));

    $response->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.version', 5)
        ->assertJsonPath('result.structuredContent.base_version', 4)
        ->assertJsonPath('result.structuredContent.changed', true)
        ->assertJsonPath('result.structuredContent.title', 'Release ledger')
        ->assertJsonPath('result.structuredContent.sharing', 'team')
        ->assertJsonPath('result.structuredContent.organization', 'rub-676');
    expect($response->json('result.structuredContent.view_url'))->toContain('/a/'.EDIT_ARTIFACT_ID)
        ->and(json_encode($response->json('result.structuredContent')))->not->toContain('Slides');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/artifacts/'.EDIT_ARTIFACT_ID.'/edits')
        && $request->hasHeader('Authorization', 'Bearer '.$token)
        && $request['base_version'] === 4
        && $request['path'] === 'index.html'
        && $request['edits'] === $edits
        && $request['provenance']['model'] === 'claude'
        && ! array_key_exists('title', $request->data()));

    expect(AuditEvent::query()->where('team_id', $team->id)
        ->where('event_type', AuditEventType::ArtifactDeployed)
        ->where('target', 'artifact:'.EDIT_ARTIFACT_ID.' version:5')
        ->count())->toBe(1);
});

test('an edit that changes nothing is not recorded as a publish', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    fakeEdit('<p>same</p>', ['changed' => false, 'version' => 4], 200);

    callEditTool($token, 'edit_artifact', oneEdit())
        ->assertJsonPath('result.structuredContent.changed', false)
        ->assertJsonPath('result.structuredContent.version', 4);

    expect(AuditEvent::query()->where('event_type', AuditEventType::ArtifactDeployed)->count())->toBe(0)
        ->and(ArtifactTypeAssignment::query()->count())->toBe(0);
});

test('an edit to a supporting file leaves the artifact type alone', function () {
    $team = Team::factory()->create();
    $token = remoteMcpToken($team);
    ArtifactTypeAssignment::factory()->create(['team_id' => $team->id, 'artifact_id' => EDIT_ARTIFACT_ID, 'artifact_type' => ArtifactType::Dashboard]);
    fakeEdit('body {}', ['path' => 'site.css', 'files' => [editFile('index.html', 'x'), editFile('site.css', 'body {}', 'text/css')]]);

    callEditTool($token, 'edit_artifact', oneEdit(extra: ['path' => 'site.css']))
        ->assertJsonPath('result.structuredContent.artifact_type', 'dashboard');
});

test('an edit warns about content the page will not run', function () {
    $token = remoteMcpToken(Team::factory()->create());
    fakeEdit('<p>x</p><script>alert(1)</script>');

    expect(callEditTool($token, 'edit_artifact', oneEdit())->json('result.structuredContent.warnings'))->not->toBeEmpty();
});

test('a refused edit names the reason and records no publish', function (string $workerCode, int $status, array $details, string $code, string $message) {
    $token = remoteMcpToken(Team::factory()->create());
    fakeEditRefusal($workerCode, $status, $details);

    $error = callEditTool($token, 'edit_artifact', oneEdit())
        ->assertJsonPath('result.isError', true)
        ->json('result');

    expect($error['structuredContent']['code'])->toBe($code)
        ->and($error['content'][0]['text'])->toContain($message)
        ->and(AuditEvent::query()->where('event_type', AuditEventType::ArtifactDeployed)->count())->toBe(0);
})->with([
    'stale' => ['stale_base', 409, ['live_version' => 6], 'stale_base', 'Nothing was published'],
    'ahead' => ['stale_base', 409, ['live_version' => 3], 'invalid_request', 'ahead of the live version 3'],
    'missing text' => ['edit_no_match', 422, ['edit_index' => 0], 'edit_no_match', 'edits[0]'],
    'repeated text' => ['edit_ambiguous_match', 422, ['edit_index' => 0], 'edit_ambiguous_match', 'more than once'],
    'missing file' => ['file_not_found', 404, ['paths' => ['a.html']], 'file_not_found', 'not in the artifact'],
    'binary file' => ['file_not_text', 422, [], 'file_not_text', 'deploy_artifact'],
    'view only' => ['forbidden', 403, [], 'edit_forbidden', 'shared with you for editing'],
    'private, deleted or another workspace' => ['artifact_not_found', 404, [], 'artifact_not_found', 'not found'],
    'race' => ['version_conflict', 409, [], 'version_conflict', 'same time'],
    'quota' => ['quota_exceeded', 403, [], 'quota_exceeded', 'get_usage'],
    'outage' => ['internal_error', 500, [], 'upstream_unavailable', 'get_artifact'],
    'a Worker without the route' => ['not_found', 404, [], 'artifact_not_found', 'not found'],
]);

test('a lost connection is reported without claiming the edit failed', function () {
    $token = remoteMcpToken(Team::factory()->create());
    fakeEdit('x');
    Http::swap(new Factory);
    Http::fake(fn () => throw new ConnectionException('timed out'));

    callEditTool($token, 'edit_artifact', oneEdit())
        ->assertJsonPath('result.structuredContent.code', 'upstream_unavailable')
        ->assertJsonPath('result.structuredContent.retryable', true);
});

test('an edit without an anchor or a base version never reaches the Worker', function (array $arguments) {
    $token = remoteMcpToken(Team::factory()->create());
    Http::fake();

    callEditTool($token, 'edit_artifact', $arguments)->assertJsonPath('result.isError', true);
    Http::assertNothingSent();
})->with([
    'empty old_text' => [oneEdit('')],
    'no new_text' => [['artifact_id' => EDIT_ARTIFACT_ID, 'base_version' => 4, 'edits' => [['old_text' => 'a']]]],
    'no base_version' => [['artifact_id' => EDIT_ARTIFACT_ID, 'edits' => [['old_text' => 'a', 'new_text' => 'b']]]],
    'no edits' => [['artifact_id' => EDIT_ARTIFACT_ID, 'base_version' => 4, 'edits' => []]],
]);

test('editing needs the deploy scope', function () {
    $team = Team::factory()->create();
    remoteMcpToken($team);
    $token = OrgJwtService::default()->mint($team, memberOfTeam($team, TeamRole::Member), TeamRole::Member, 300, ['artifacts:read'])['token'];
    Http::fake();

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'edit_artifact', 'arguments' => oneEdit()],
    ]);

    expect($response->getContent())->toContain('artifacts:deploy')->not->toContain('view_url');
    Http::assertNothingSent();
});

test('a version published without a title returns the title the artifact keeps', function (?string $stored, ?string $sent, ?string $expected) {
    $token = remoteMcpToken(Team::factory()->create());
    fakeEdit('x');
    Http::swap(new Factory);
    Http::fake(['worker.test/v1/artifacts/*/versions' => Http::response([
        'id' => EDIT_ARTIFACT_ID, 'version' => 2, 'created' => false, 'missing_files' => [], 'tier' => 'secure', 'sharing' => 'team',
        ...($stored === null ? [] : ['title' => $stored]),
    ], 201)]);

    callEditTool($token, 'deploy_artifact', array_filter([
        'html' => '<title>Guessed from HTML</title><p>x</p>', 'artifact_id' => EDIT_ARTIFACT_ID, 'base_version' => 1, 'title' => $sent,
    ]))->assertJsonPath('result.structuredContent.title', $expected);
})->with([
    'kept title' => ['Release ledger', null, 'Release ledger'],
    'new title' => ['Renamed ledger', 'Renamed ledger', 'Renamed ledger'],
    'older Worker, title sent' => [null, 'Renamed ledger', 'Renamed ledger'],
    'older Worker, no title' => [null, null, null],
]);
