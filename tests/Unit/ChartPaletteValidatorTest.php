<?php

use App\Mcp\Support\ArtifactContentWarnings;
use App\Services\Dataviz\ChartPaletteValidator;

test('PHP ChartPaletteValidator matches every shared vector in palette-vectors.json', function () {
    $fixturePath = dirname(__DIR__, 2).'/skills/artfct-dataviz/scripts/fixtures/palette-vectors.json';
    $fixture = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);

    expect($fixture['vectors'] ?? [])->not->toBeEmpty();

    foreach ($fixture['vectors'] as $vector) {
        $result = ChartPaletteValidator::validate(
            $vector['colors'],
            $vector['mode'],
            $vector['surface'],
            (bool) $vector['all_pairs'],
        );

        expect($result['ok'])->toBe($vector['expect_ok'], "Vector [{$vector['name']}] ok mismatch");

        $codes = array_values(array_unique(array_map(
            fn (array $v): string => (string) $v['code'],
            $result['violations'],
        )));

        foreach ($vector['expect_codes'] as $expectedCode) {
            expect($codes)->toContain($expectedCode);
        }
    }
});

test('ArtifactContentWarnings validates chart palettes in tokens.json and flags unknown /__artfct/ asset paths', function () {
    $validTokens = json_encode([
        'color' => [
            ['name' => '--chart-surface', 'value' => 'light-dark(#fbfaf8, #1c1b18)'],
            ['name' => '--chart-series-1', 'value' => 'light-dark(#0f5ec4, #6ea8ff)'],
            ['name' => '--chart-series-2', 'value' => 'light-dark(#c84c09, #ff9a5a)'],
            ['name' => '--chart-series-3', 'value' => 'light-dark(#167c5c, #4fd1a5)'],
        ],
    ], JSON_THROW_ON_ERROR);

    $validWarnings = ArtifactContentWarnings::for([
        [
            'path' => 'index.html',
            'content_type' => 'text/html',
            'bytes' => '<!doctype html><link rel="stylesheet" href="/__artfct/fonts/manrope.css"><script src="/__artfct/runtime.js" defer></script>',
        ],
        [
            'path' => 'tokens.json',
            'content_type' => 'application/json',
            'bytes' => $validTokens,
        ],
    ]);

    expect($validWarnings)->toBe([]);

    $badTokens = json_encode([
        'color' => [
            ['name' => '--chart-surface', 'value' => '#fbfaf8'],
            ['name' => '--chart-series-1', 'value' => '#9e5c24'],
            ['name' => '--chart-series-2', 'value' => '#6e7226'],
        ],
    ], JSON_THROW_ON_ERROR);

    $badWarnings = ArtifactContentWarnings::for([
        [
            'path' => 'index.html',
            'content_type' => 'text/html',
            'bytes' => '<!doctype html><link rel="stylesheet" href="/__artfct/fonts/inter.css"><script src="/__artfct/runtime.min.js" defer></script>',
        ],
        [
            'path' => 'tokens.json',
            'content_type' => 'application/json',
            'bytes' => $badTokens,
        ],
    ]);

    $joined = implode("\n", $badWarnings);

    expect($joined)->toContain('/__artfct/fonts/inter.css')
        ->toContain('/__artfct/runtime.min.js')
        ->toContain('protanopia_collision')
        ->toContain('deuteranopia_collision');
});

test('ArtifactContentWarnings preserves sparse --chart-series-N slot numbers in palette violation warnings', function () {
    $sparseTokens = json_encode([
        'color' => [
            ['name' => '--chart-surface', 'value' => '#fbfaf8'],
            ['name' => '--chart-series-1', 'value' => '#9e5c24'],
            ['name' => '--chart-series-4', 'value' => '#6e7226'],
        ],
    ], JSON_THROW_ON_ERROR);

    $warnings = ArtifactContentWarnings::for([
        [
            'path' => 'tokens.json',
            'content_type' => 'application/json',
            'bytes' => $sparseTokens,
        ],
    ]);

    $joined = implode("\n", $warnings);

    expect($joined)->toContain('`--chart-series-1` and `--chart-series-4`')
        ->not->toContain('`--chart-series-2`');
});
