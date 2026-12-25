<?php

use App\Services\Templates\TemplateCatalog;
use Symfony\Component\Process\Process;

test('flagship dashboard template passes TemplateCatalog validation and declares living data metadata', function () {
    $catalog = TemplateCatalog::default();

    expect($catalog->validate('dashboard'))->toBe([]);

    $template = $catalog->find('dashboard');
    expect($template)->not->toBeNull()
        ->and($template->artifactType)->toBe('dashboard')
        ->and($template->contentKeptIn)->toBe(['database' => ['items'], 'files' => ['data.json']])
        ->and($template->db['collections'])->toHaveKey('items')
        ->and($template->files)->toHaveKeys(['index.html', 'styles.css', 'app.js', 'data.json', 'SKILL.md']);

    $html = $template->files['index.html'];
    expect($html)
        ->toContain('name="artfct:search"')
        ->toContain('/__artfct/fonts/instrument-sans.css')
        ->toContain('/__artfct/runtime.js')
        ->toContain('<details class="table-twin">');

    $appJs = $template->files['app.js'];
    expect($appJs)
        ->toContain("window.artfct.use('db')")
        ->toContain('window.artfct.hot')
        ->toContain('ResizeObserver')
        ->toContain('Could not load metrics from data.json');
});

test('flagship dashboard chart palette passes the deterministic CVD and WCAG validator in light and dark modes', function () {
    $css = (string) file_get_contents(resource_path('templates/dashboard/files/styles.css'));
    preg_match_all('/--chart-series-[1-8]:\s*light-dark\((#[0-9a-fA-F]{6}),\s*(#[0-9a-fA-F]{6})\)/', $css, $matches);

    expect($matches[1])->toHaveCount(8)
        ->and($matches[2])->toHaveCount(8);

    foreach (['light' => [$matches[1], '#fbfaf8'], 'dark' => [$matches[2], '#1c1b18']] as $mode => [$colors, $surface]) {
        $process = new Process([
            'node',
            base_path('skills/artfct-dataviz/scripts/validate-palette.mjs'),
            '--mode', $mode,
            '--surface', $surface,
            '--colors', implode(',', $colors),
        ]);
        $process->run();

        expect($process->isSuccessful())->toBeTrue("{$mode} palette failed validator: {$process->getOutput()}");
    }
});
