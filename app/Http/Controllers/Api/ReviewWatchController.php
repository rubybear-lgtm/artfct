<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Reviews\ReviewService;
use App\Support\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;

/**
 * RUB-720: the unauthenticated watch link. It answers with the review's change
 * number as plain text and nothing else: no cookie, no session, no content.
 *
 * Two limits. A genuinely signed link counts against its own bucket, so one
 * link cannot starve another, and a forged token never creates a bucket. A
 * refused request counts against the client address, but a valid link never
 * does, so a flood of bad links cannot lock out a caller holding a good one.
 */
class ReviewWatchController extends Controller
{
    private const LINK_ATTEMPTS_PER_MINUTE = 30;

    private const REFUSALS_PER_MINUTE = 120;

    public function __construct(private ReviewService $reviews) {}

    public function __invoke(Request $request, string $token): Response
    {
        $publicId = $this->reviews->watchPublicId($token);

        if ($publicId !== null) {
            $linkKey = 'review-watch-link:'.hash('sha256', $token);

            if (RateLimiter::tooManyAttempts($linkKey, self::LINK_ATTEMPTS_PER_MINUTE)) {
                return $this->throttled();
            }

            RateLimiter::hit($linkKey, 60);

            $number = $this->reviews->watchNumber($publicId);

            if ($number !== null) {
                return $this->plain((string) $number);
            }
        }

        $refusalKey = 'review-watch-refused:'.ClientIp::for($request);

        if (RateLimiter::tooManyAttempts($refusalKey, self::REFUSALS_PER_MINUTE)) {
            return $this->throttled();
        }

        RateLimiter::hit($refusalKey, 60);

        return $this->plain('Not found', 404);
    }

    private function throttled(): Response
    {
        return $this->plain('Too many requests', 429, ['Retry-After' => '60']);
    }

    /** @param  array<string, string>  $headers */
    private function plain(string $body, int $status = 200, array $headers = []): Response
    {
        return response($body, $status, $headers + [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
