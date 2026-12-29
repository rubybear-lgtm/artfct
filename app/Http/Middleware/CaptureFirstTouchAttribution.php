<?php

namespace App\Http\Middleware;

use App\Services\Analytics\FirstTouchAttribution;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Persist first-touch UTMs / referrer / landing path on the first marketing
 * or app page view. Session holds the live values; a first-party cookie
 * (`artfct_ft`, ~30 days) is the fallback after the session expires.
 */
final class CaptureFirstTouchAttribution
{
    public function __construct(private FirstTouchAttribution $firstTouch) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && ! $request->expectsJson()) {
            $this->firstTouch->captureFromRequest($request);
        }

        return $next($request);
    }
}
