<?php

use App\Http\Controllers\ArtifactReviewController;
use App\Http\Controllers\ArtifactViewerController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\ConnectController;
use App\Http\Controllers\DocsController;
use App\Http\Controllers\IndexNowKeyController;
use App\Http\Controllers\JwksController;
use App\Http\Controllers\LandingMediaController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\LlmsTextController;
use App\Http\Controllers\McpFontController;
use App\Http\Controllers\McpServerCardController;
use App\Http\Controllers\OpenAiAppsChallengeController;
use App\Http\Controllers\OpenApiController;
use App\Http\Controllers\PolisWebhookController;
use App\Http\Controllers\RobotsController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\WorkerEventController;
use App\Services\Blog\BlogContent;
use App\Services\Blog\BlogPost;
use App\Support\AiToolSetup;
use App\Support\IndexNowKey;
use App\Support\LandingAnswers;
use App\Support\PublicPricing;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// The homepage links every setup guide and the newest posts so crawlers reach
// them from `/`, not only from the sitemap (RUB-488).
Route::get('/', fn (BlogContent $blog) => Inertia::render('landing', [
    'meta' => [
        'title' => 'Artfct: shared context and AI artifacts for every agent',
        'description' => LandingAnswers::DESCRIPTION,
    ],
    'answers' => LandingAnswers::ITEMS,
    'agentSetupPrompt' => AiToolSetup::forCurrentEnvironment()->agentSetupPrompt(),
    'connectGuides' => collect(AiToolSetup::forCurrentEnvironment()->guides())
        ->map(fn (array $guide): array => ['id' => $guide['id'], 'label' => $guide['label']])
        ->values()
        ->all(),
    'latestPosts' => collect($blog->all())
        ->take(3)
        ->map(fn (BlogPost $post): array => ['slug' => $post->slug, 'title' => $post->title])
        ->values()
        ->all(),
    'freePlanSummary' => PublicPricing::freePlanSummary(),
]))->withoutMiddleware(AddLinkHeadersForPreloadedAssets::class)->name('home');

Route::get('/media/landing/{file}', LandingMediaController::class)
    ->withoutMiddleware('web')
    ->name('landing.media');

Route::get('/mcp-fonts/{file}', McpFontController::class)
    ->withoutMiddleware('web')
    ->name('mcp.fonts');

Route::get('/docs', DocsController::class)->name('docs');
Route::get('/openapi.json', OpenApiController::class)->name('openapi');

// The /connect hub and one page per connectable AI tool. Both read
// AiToolSetup, the same source the docs page and /llms-full.txt render from,
// so a setup step cannot drift between them.
Route::get('/connect', [ConnectController::class, 'index'])->name('connect.index');
Route::get('/connect/{tool}', [ConnectController::class, 'show'])
    ->where('tool', '[a-z0-9-]+')
    ->name('connect.show');
Route::get('/llms.txt', [LlmsTextController::class, 'index'])->name('llms.index');
Route::get('/llms-full.txt', [LlmsTextController::class, 'full'])->name('llms.full');

Route::get('/terms', [LegalController::class, 'terms'])->name('terms');
Route::get('/privacy', [LegalController::class, 'privacy'])->name('privacy');
Route::get('/support', [LegalController::class, 'support'])->name('support');
Route::middleware('auth')->group(function () {
    Route::get('/terms/accept', [LegalController::class, 'showAcceptance'])->name('terms.accept.show');
    Route::post('/terms/accept', [LegalController::class, 'accept'])->name('terms.accept');
});

// Both blog routes read the Markdown files through BlogContent; there is no
// post list in this file any more.
Route::get('/blog', [BlogController::class, 'index'])->name('blog');

// Retired posts that search engines still list (RUB-491).
Route::get('/blog/{retired}', fn () => redirect('/blog', 301))
    ->whereIn('retired', ['ai-presentations', 'developer-tools', 'mermaid-diagrams']);

Route::get('/artfct-pstack', fn () => redirect('/blog/artfct-pstack', 301));

Route::get('/blog/{slug}', [BlogController::class, 'show'])
    ->where('slug', '[a-z0-9-]+')
    ->name('blog.show');

// ── sitemap ───────────────────────────────────────────────────────────────────

Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('/robots.txt', RobotsController::class)->name('robots');

// IndexNow ownership key (public verification token). Registered after the
// specific `.txt` routes above so llms/robots keep their handlers. The
// charset matches IndexNow (8–128 of [A-Za-z0-9-]); the controller still
// requires an exact match to the configured key.
Route::get('/{key}.txt', IndexNowKeyController::class)
    ->where('key', IndexNowKey::PATTERN)
    ->name('indexnow.key');

// Retired marketing URLs Google still requests as 4xx (RUB-513). Send them to
// the closest live page so the 4xx report clears without inventing pages.
// GET-only, same shape as the retired blog redirect above, so the isolation
// matrix keys them as ordinary public GETs.
Route::get('/pricing', fn () => redirect('/#plans', 301));
// The free tool page was removed; links to it land on the home page.
Route::get('/free', fn () => redirect('/', 301));
Route::get('/signup', fn () => redirect('/login?screen_hint=sign-up', 301));
Route::get('/app', fn () => redirect('/', 301));
Route::get('/dashboard', fn () => redirect('/', 301));

// ── artifact viewer (RUB-438 / RUB-439) ──────────────────────────────────────
//
// One short route for every sharing level. The viewer is addressed by artifact
// id alone: a signed-in member's artifact is resolved from their own
// memberships, and an artifact no team of theirs owns is resolved through the
// Worker's public read. A team the visitor is not in is never named; an id
// that is neither the visitor's nor public is one and the same page, or one and
// the same sign-in redirect, so the route is never an existence oracle.
//
// `artifacts.show` and `artifacts.version` are deliberately outside `auth`: a
// public artifact renders for anyone, and a team/private one sends a signed-out
// visitor to sign in and back. A version is named in the path as
// `/a/{id}/v/{n}`; `?version=` on `artifacts.show` stays supported for older
// links. Sharing and download stay authenticated.
Route::get('a/{artifactId}', [ArtifactViewerController::class, 'show'])->name('artifacts.show');
Route::get('a/{artifactId}/v/{version}', [ArtifactViewerController::class, 'show'])
    ->whereNumber('version')
    ->name('artifacts.version');
Route::get('a/{artifactId}/freshness', [ArtifactViewerController::class, 'freshness'])->name('artifacts.freshness');

Route::middleware('auth')->group(function () {
    Route::patch('a/{artifactId}/sharing', [ArtifactViewerController::class, 'updateSharing'])->name('artifacts.sharing.update');
    Route::post('a/{artifactId}/comments', [ArtifactViewerController::class, 'storeComment'])->middleware('throttle:artifact-comment-store')->name('artifacts.comments.store');
    Route::patch('a/{artifactId}/comments/{commentId}', [ArtifactViewerController::class, 'resolveComment'])->whereNumber('commentId')->middleware('throttle:artifact-comment-resolve')->name('artifacts.comments.resolve');
    Route::get('a/{artifactId}/open', [ArtifactViewerController::class, 'open'])->name('artifacts.open');
    Route::get('a/{artifactId}/download', [ArtifactViewerController::class, 'download'])->name('artifacts.download');
    Route::get('a/{artifactId}/download.html', [ArtifactViewerController::class, 'downloadHtml'])->name('artifacts.download.html');
    Route::get('a/{artifactId}/download-handoff.zip', [ArtifactViewerController::class, 'downloadHandoff'])->name('artifacts.download.handoff');

    // The review page (RUB-714). Sign-off is the only write here that a person
    // makes as themselves; no MCP, API or org-token route reaches these.
    Route::get('a/{artifactId}/review', [ArtifactReviewController::class, 'show'])->name('artifacts.review');
    Route::post('a/{artifactId}/review', [ArtifactReviewController::class, 'start'])->name('artifacts.review.start');
    Route::post('a/{artifactId}/review/seats', [ArtifactReviewController::class, 'storeSeat'])->name('artifacts.review.seats.store');
    Route::delete('a/{artifactId}/review/seats/{seatId}', [ArtifactReviewController::class, 'removeSeat'])->whereNumber('seatId')->name('artifacts.review.seats.remove');
    Route::post('a/{artifactId}/review/seats/{seatId}/reset', [ArtifactReviewController::class, 'resetSeat'])->whereNumber('seatId')->name('artifacts.review.seats.reset');
    Route::post('a/{artifactId}/review/comments', [ArtifactReviewController::class, 'storeComment'])->middleware('throttle:artifact-comment-store')->name('artifacts.review.comments.store');
    Route::post('a/{artifactId}/review/close', [ArtifactReviewController::class, 'close'])->name('artifacts.review.close');
    Route::post('a/{artifactId}/review/note', [ArtifactReviewController::class, 'editNote'])->name('artifacts.review.note');
    Route::post('a/{artifactId}/review/approve', [ArtifactReviewController::class, 'approve'])->name('artifacts.review.approve');
});

// ── identity (spec 06) ──────────────────────────────────────────────────────

require __DIR__.'/auth.php';
require __DIR__.'/oauth.php';
require __DIR__.'/teams.php';
require __DIR__.'/ops.php';

Route::post('internal/worker-events', WorkerEventController::class)->name('internal.worker-events');

Route::post('webhooks/stripe', StripeWebhookController::class)->name('webhooks.stripe');
Route::post('webhooks/polis', PolisWebhookController::class)->name('webhooks.polis');

Route::get('.well-known/jwks.json', JwksController::class)->name('jwks');
Route::get('.well-known/mcp/server-card.json', McpServerCardController::class)->name('mcp.server-card');
Route::get('.well-known/openai-apps-challenge', OpenAiAppsChallengeController::class)
    ->name('openai.apps-challenge');
