<?php

use App\Mcp\Support\ArtifactContentWarnings;
use App\Models\Team;
use App\Services\Artifacts\ArtifactPublisher;
use App\Services\Indexing\ExtractionHeuristics;
use Illuminate\Support\Facades\Http;

test('ArtifactPublisher maps csv and txt extensions to UTF-8 text media types', function () {
    expect(ArtifactPublisher::contentTypeFor('metrics.csv'))->toBe('text/csv; charset=utf-8')
        ->and(ArtifactPublisher::contentTypeFor('NOTES.TXT'))->toBe('text/plain; charset=utf-8');
});

test('ArtifactContentWarnings flags inline SVG foreignObject and script inside HTML', function () {
    $html = '<!doctype html><html><body><svg viewBox="0 0 100 100"><foreignObject width="50" height="50"><div>x</div></foreignObject><script>alert(1)</script></svg></body></html>';
    $warnings = ArtifactContentWarnings::for([
        ['path' => 'index.html', 'bytes' => $html, 'content_type' => 'text/html; charset=utf-8'],
    ]);

    $joined = implode(' ', $warnings);
    expect($joined)->toContain('<foreignObject>')
        ->and($joined)->toContain('Inline `<svg>` in index.html contains `<script>`');
});

test('ArtifactContentWarnings flags runtime fetch without db or sibling data files and does not false-positive when present', function () {
    $files = [
        ['path' => 'index.html', 'bytes' => '<!doctype html><html><body><script src="app.js"></script></body></html>', 'content_type' => 'text/html; charset=utf-8'],
        ['path' => 'app.js', 'bytes' => "fetch('/api/rows').then(r => r.json());", 'content_type' => 'text/javascript'],
    ];

    $withoutData = ArtifactContentWarnings::for($files, hasDatabase: false);
    expect(implode(' ', $withoutData))->toContain('calls `fetch()` at runtime');

    $withDb = ArtifactContentWarnings::for($files, hasDatabase: true);
    expect(implode(' ', $withDb))->not->toContain('calls `fetch()` at runtime');

    $withSiblingJson = ArtifactContentWarnings::for([
        ...$files,
        ['path' => 'data.json', 'bytes' => '{"rows":[]}', 'content_type' => 'application/json'],
    ], hasDatabase: false);
    expect(implode(' ', $withSiblingJson))->not->toContain('calls `fetch()` at runtime');

    // Partial edits or version publishes omitting `db` pass null (unknown) and must not false-positive.
    $unknownState = ArtifactContentWarnings::for([$files[1]], hasDatabase: null);
    expect(implode(' ', $unknownState))->not->toContain('calls `fetch()` at runtime');
});

test('ExtractionHeuristics indexes artfct:search meta on chrome-heavy pages and reads meta description', function () {
    $html = '<!doctype html><html><head>'
        .'<meta content="Q4 latency fell 38% across EU regions after v4.2." name="description">'
        .'<meta name="artfct:search" content="checkout latency eu-west v4.2 p99 142ms">'
        .'<title>Latency Report</title></head>'
        .'<body><header><h1>Latency Report</h1><p>Loading live telemetry rows from database...</p></header></body></html>';

    expect(ExtractionHeuristics::metaContent($html, 'description'))
        ->toBe('Q4 latency fell 38% across EU regions after v4.2.')
        ->and(ExtractionHeuristics::metaContent($html, 'artfct:search'))
        ->toBe('checkout latency eu-west v4.2 p99 142ms');

    $extracted = ExtractionHeuristics::extractWithoutRender($html);
    expect($extracted)->not->toBeNull()
        ->and($extracted['text'])->toContain('checkout latency eu-west v4.2 p99 142ms');
});

test('artfct:search meta does not suppress headless rendering on hydration shells and is appended after render', function () {
    $shell = '<!doctype html><html><head>'
        .'<meta name="artfct:search" content="Q4 ARR $4.2M EMEA expansion retention cohort dashboard metrics">'
        .'</head><body><div id="root"></div><script src="app.js"></script></body></html>';

    expect(ExtractionHeuristics::needsRender($shell))->toBeTrue()
        ->and(ExtractionHeuristics::extractWithoutRender($shell))->toBeNull()
        ->and(ExtractionHeuristics::appendSearchMeta('Rendered ARR table', $shell))
        ->toContain('Rendered ARR table')
        ->toContain('Q4 ARR $4.2M EMEA expansion retention cohort dashboard metrics');
});

test('metaContent ignores HTML comments and Markdown fences and preserves arrows inside quoted attributes', function () {
    $commented = '<!doctype html><html><head><!-- <meta name="description" content="Replace this summary"> --></head><body><p>Body</p></body></html>';
    $markdown = "# Guide\n\n```html\n<meta name=\"description\" content=\"Your page summary\">\n```\n";
    $withArrow = '<!doctype html><html><head><meta name="description" content="Churn fell 4% -> 2% in EMEA"></head><body><p>Body</p></body></html>';

    expect(ExtractionHeuristics::metaContent($commented, 'description'))->toBeNull()
        ->and(ExtractionHeuristics::metaContent($markdown, 'description'))->toBeNull()
        ->and(ExtractionHeuristics::metaContent($withArrow, 'description'))->toBe('Churn fell 4% -> 2% in EMEA');
});

test('edit_artifact surfaces validation_failed message when a JSON edit produces invalid JSON', function () {
    $team = Team::factory()->create(['slug' => 'rub-683-badjson']);
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts/*/edits' => Http::response([
            'error' => [
                'code' => 'validation_failed',
                'message' => 'Edited JSON file `data.json` is not valid JSON: EOF while parsing a list at line 1 column 3',
            ],
        ], 422),
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => [
            'name' => 'edit_artifact',
            'arguments' => [
                'artifact_id' => 'abc123def4567',
                'base_version' => 1,
                'path' => 'data.json',
                'edits' => [['old_text' => '[1]', 'new_text' => '[1,']],
            ],
        ],
    ])->assertOk()->assertJsonPath('result.isError', true);

    expect($response->json('result.content.0._meta.artfct.errorCode'))->toBe('validation_failed')
        ->and($response->json('result.content.0.text'))->toContain('data.json')
        ->and($response->json('result.content.0.text'))->toContain('not valid JSON');
});

test('metaContent skips invalid UTF-8 values so non-UTF-8 pages still publish via deploy_artifact', function () {
    $html = "<!doctype html><html><head><title>Q3 Summary</title><meta name=\"description\" content=\"R\xe9sum\xe9 of Q3\"></head><body><p>Body</p></body></html>";

    expect(ExtractionHeuristics::metaContent($html, 'description'))->toBeNull();

    $team = Team::factory()->create(['slug' => 'rub-683-latin1']);
    $token = remoteMcpToken($team);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/artifacts' => Http::response([
            'id' => 'lat1n1def4567',
            'version' => 1,
            'tier' => 'public',
            'sharing' => 'public',
            'url' => 'https://artfct.dev/a/lat1n1def4567',
            'missing_files' => [],
        ], 201),
    ]);

    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => [
            'name' => 'deploy_artifact',
            'arguments' => [
                'sharing' => 'public',
                'files' => [
                    [
                        'path' => 'index.html',
                        'encoding' => 'base64',
                        'content' => base64_encode($html),
                    ],
                ],
            ],
        ],
    ])->assertOk();

    expect($response->json('result.isError'))->toBeFalsy($response->getContent());
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/artifacts')
        && $request['title'] === 'Q3 Summary'
        && $request['description'] === 'Q3 Summary');
});
