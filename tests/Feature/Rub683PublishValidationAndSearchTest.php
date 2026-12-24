<?php

use App\Mcp\Support\ArtifactContentWarnings;
use App\Services\Artifacts\ArtifactPublisher;
use App\Services\Indexing\ExtractionHeuristics;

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
