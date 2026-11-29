<?php

use App\Support\McpFonts;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->publicPath = storage_path('framework/testing/mcp-fonts');
    File::ensureDirectoryExists($this->publicPath.'/build/assets');
    app()->usePublicPath($this->publicPath);
});

afterEach(fn () => File::deleteDirectory($this->publicPath));

test('MCP font rules point at this app and only name the design system families', function () {
    File::put($this->publicPath.'/build/fonts-manifest.json', json_encode(['style' => ['familyStyles' => [
        'instrument-sans' => '@font-face { src: url("/build/assets/instrument-sans-400.woff2"); }',
        'manrope' => '@font-face { src: url("/build/assets/manrope-400.woff2"); }',
    ]]]));

    expect(McpFonts::css())
        ->toContain(rtrim((string) config('app.url'), '/').'/mcp-fonts/manrope-400.woff2')
        ->not->toContain('instrument-sans');
});

test('MCP font rules are empty without a build', function () {
    expect(McpFonts::css())->toBe('');
});

test('an MCP font is served cross-origin without a session', function () {
    File::put($this->publicPath.'/build/assets/manrope-400-normal-abc.woff2', 'font');

    $response = $this->get('/mcp-fonts/manrope-400-normal-abc.woff2')
        ->assertOk()
        ->assertHeader('Content-Type', 'font/woff2')
        ->assertHeader('Access-Control-Allow-Origin', '*');

    expect($response->headers->getCookies())->toBeEmpty();
});

test('only design system font files are served', function (string $file) {
    File::put($this->publicPath.'/build/assets/app-abc.js', 'js');
    File::put($this->publicPath.'/build/assets/instrument-sans-400.woff2', 'font');

    $this->get('/mcp-fonts/'.$file)->assertNotFound();
})->with(['app-abc.js', 'instrument-sans-400.woff2', 'manrope-missing.woff2', '..%2Fmanifest.json']);
