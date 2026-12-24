<?php

namespace App\Http\Middleware;

use App\Support\SelfHosted;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces an explicit web session idle timeout when configured or when
 * Regulated Mode is active (`ARTFCT_REGULATED_MODE=true`, default 15 min).
 */
class EnforceSessionIdleTimeout
{
    public const SESSION_KEY = 'last_activity_at';

    public function handle(Request $request, Closure $next): Response
    {
        $timeoutMinutes = SelfHosted::sessionIdleTimeoutMinutes();

        if ($timeoutMinutes === null || ! $request->hasSession() || ! Auth::check()) {
            return $next($request);
        }

        $now = now()->getTimestamp();
        $lastActivity = $request->session()->get(self::SESSION_KEY);

        if (is_int($lastActivity) && ($now - $lastActivity) >= ($timeoutMinutes * 60)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => 'Session expired due to inactivity.',
                ], 401);
            }

            return redirect()->route('login');
        }

        $request->session()->put(self::SESSION_KEY, $now);

        return $next($request);
    }
}
