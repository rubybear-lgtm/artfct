<?php

namespace App\Http\Controllers;

use App\Support\McpFonts;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves the fonts of the MCP App views. The views run on the host's own origin,
 * so the browser only accepts a font that allows cross-origin use.
 */
class McpFontController extends Controller
{
    public function __invoke(string $file): BinaryFileResponse
    {
        abort_unless(preg_match(McpFonts::FILE_PATTERN, $file) === 1, 404);

        $path = McpFonts::directory().'/'.$file;

        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => str_ends_with($file, '.woff2') ? 'font/woff2' : 'font/woff',
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
