<?php

namespace App\Services\Reviews;

use App\Contracts\ArtifactContentSource;
use App\Models\Review;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * "Changes since vN" on the review page (RUB-719). Reads the version the
 * signed-in reviewer last acted on from the Worker and diffs its visible text
 * against the current page. Runs only after the page's own access checks.
 */
final class ReviewVersionDiff
{
    /** Pages over this size are not diffed; the check runs before any text is parsed. */
    public const MAX_HTML_BYTES = 1_000_000;

    public function __construct(
        private readonly ReviewService $reviews,
        private readonly ArtifactContentSource $content,
    ) {}

    /**
     * @return ?array{from: int, to: int, status: 'unchanged'|'changed'|'too_large'|'unavailable', segments: list<array{op: 'equal'|'added'|'removed'|'gap', text: string}>}
     *                                                                                                                                                                       null when the reviewer is already on the current version
     */
    public function forReviewer(Review $review, User $reviewer, ArtifactSnapshot $current, string $orgSlug, string $currentHtml): ?array
    {
        $from = $this->reviews->reviewedVersion($review, $reviewer->id) ?? $review->started_version;

        if ($from >= $current->version || $from < 1) {
            return null;
        }

        $base = ['from' => $from, 'to' => $current->version];

        if (strlen($currentHtml) > self::MAX_HTML_BYTES) {
            return $base + ['status' => 'too_large', 'segments' => []];
        }

        try {
            $previousHtml = $this->content->fetchVersion($orgSlug, $current->artifactId, $from);
        } catch (ConnectionException|RequestException) {
            $previousHtml = null;
        }

        if ($previousHtml === null || strlen($previousHtml) > self::MAX_HTML_BYTES) {
            return $base + ['status' => 'unavailable', 'segments' => []];
        }

        return $base + PageTextDiff::between(self::bodyText($previousHtml), self::bodyText($currentHtml));
    }

    /** The page's visible body text. The head holds the title and metadata, which are not page text to compare. */
    private static function bodyText(string $html): string
    {
        return ReviewService::pageText(preg_replace('#<head\b[^>]*>.*?</head>#is', ' ', $html) ?? $html);
    }
}
