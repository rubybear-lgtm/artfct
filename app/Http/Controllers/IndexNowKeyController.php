<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\IndexNowKey;
use Illuminate\Http\Response;

/**
 * Serves the IndexNow ownership key at `GET /{key}.txt`. The path must match
 * the configured key so `INDEXNOW_KEY` overrides work without editing files.
 * Disabled (`INDEXNOW_ENABLED=false`) fails closed with 404 so engines and the
 * post-release live probe both see the host as not participating.
 */
final class IndexNowKeyController extends Controller
{
    public function __invoke(string $key): Response
    {
        if (! (bool) config('services.indexnow.enabled')) {
            abort(404);
        }

        $configured = IndexNowKey::configured();

        if ($configured === '' || ! hash_equals($configured, $key)) {
            abort(404);
        }

        return response($configured, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
