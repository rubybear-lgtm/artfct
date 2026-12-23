<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serves the IndexNow ownership key at `GET /{key}.txt`. The path must match
 * the configured key so `INDEXNOW_KEY` overrides work without editing files.
 */
final class IndexNowKeyController extends Controller
{
    public function __invoke(string $key): Response
    {
        $configured = trim((string) config('services.indexnow.key'));

        if ($configured === '' || ! hash_equals($configured, $key)) {
            abort(404);
        }

        return response($configured, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
