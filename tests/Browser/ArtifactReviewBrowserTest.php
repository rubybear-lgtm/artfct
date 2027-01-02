<?php

use App\Actions\Teams\CreateTeam;
use App\Contracts\ArtifactContentSource;
use App\Contracts\ArtifactDirectory;
use App\Enums\ReviewApp;
use App\Models\ArtifactComment;
use App\Models\User;
use App\Services\Reviews\ArtifactSnapshot;
use App\Services\Reviews\ReviewActor;
use App\Services\Reviews\ReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * RUB-714: the review page mounts in a browser with a seeded review. The rules
 * and access are asserted in tests/Feature/ArtifactReviewPageTest.php.
 */

const REVIEW_BROWSER_ARTIFACT_ID = 'rvb0000000a1c';

function reviewBrowserSetup(): array
{
    config([
        'services.artifact_access.token_secret' => 'browser-artifact-secret',
        'services.artifact_access.origin_suffix' => '.localhost',
    ]);
    $owner = User::factory()->create(['name' => 'Review Owner', 'email' => 'review-owner@example.com']);
    $team = app(CreateTeam::class)->handle($owner, 'Review Browser');
    $html = '<h1>Rollout plan</h1><p>Revenue grew 12% in Q3.</p>';
    app(ArtifactDirectory::class)->seedArtifact([
        'id' => REVIEW_BROWSER_ARTIFACT_ID,
        'org_id' => $team->slug,
        'user_id' => $owner->id,
        'title' => 'Rollout plan',
        'content_hash' => md5($html),
        'created_at' => now()->subDay()->toIso8601String(),
        'revoked_at' => null,
    ]);
    app(ArtifactContentSource::class)->seed($team->slug, REVIEW_BROWSER_ARTIFACT_ID, $html, version: 1);

    $service = app(ReviewService::class);
    $actor = new ReviewActor($owner->id, "user:{$owner->id}");
    $review = $service->start($team, $actor, new ArtifactSnapshot(REVIEW_BROWSER_ARTIFACT_ID, 1, 'Rollout plan'), 'Is the rollout plan ready?', ['Claude seat'], 'browser-start');
    $seat = $review->seats()->first();
    $service->join($review, new ReviewActor($owner->id, 'conn:3', 'Claude Code'), new ArtifactSnapshot(REVIEW_BROWSER_ARTIFACT_ID, 1, 'Rollout plan'), $service->seatCode($review, $seat), ReviewApp::ClaudeCode, 'Claude Opus');

    return [$owner];
}

test('the review page shows the question, the seat and the approve action on desktop', function () {
    [$owner] = reviewBrowserSetup();
    test()->actingAs($owner);

    visit('/a/'.REVIEW_BROWSER_ARTIFACT_ID.'/review')
        ->resize(1280, 800)
        ->assertSee('Is the rollout plan ready?')
        ->assertSee('Claude seat')
        ->assertSee('Approve v1')
        ->assertNoJavaScriptErrors();
});

test('the review page fits at phone width with its composer in reach', function () {
    [$owner] = reviewBrowserSetup();
    test()->actingAs($owner);

    visit('/a/'.REVIEW_BROWSER_ARTIFACT_ID.'/review')
        ->resize(390, 844)
        ->assertSee('Is the rollout plan ready?')
        ->assertSee('Request changes')
        ->assertNoJavaScriptErrors();
});

test('the page tab frames the artifact on its isolated origin with the section outline beside it', function () {
    [$owner] = reviewBrowserSetup();
    test()->actingAs($owner);

    visit('/a/'.REVIEW_BROWSER_ARTIFACT_ID.'/review')
        ->resize(1280, 800)
        ->click("nav[aria-label='Review sections'] button:nth-child(2)")
        ->assertPresent('@review-frame')
        ->assertSee('Sections')
        ->assertNoJavaScriptErrors();
});

/**
 * Dispatches a message event on the review page as if a window sent it. The
 * real frame and script are exercised by scripts/review-highlights-e2e.mjs;
 * here the page's own checks are what is under test.
 */
function reviewFrameMessage(mixed $page, array $data, bool $fromFrameOrigin = true, bool $fromFrame = true): void
{
    $json = json_encode($data, JSON_THROW_ON_ERROR);
    $origin = $fromFrameOrigin ? 'new URL(frame.src).origin' : "'https://elsewhere.example'";
    $source = $fromFrame ? 'frame.contentWindow' : 'window';

    $page->script("(() => { const frame = document.querySelector('[data-testid=review-frame]'); window.dispatchEvent(new MessageEvent('message', { data: {$json}, origin: {$origin}, source: {$source} })); })()");
    $page->wait(0.3);
}

function reviewSelectionMessage(string $quote, string $prefix = '', string $suffix = ''): array
{
    return ['type' => 'artfct:review-selection', 'selection' => ['quote' => $quote, 'prefix' => $prefix, 'suffix' => $suffix]];
}

test('the page frame can offer a quote but only the reader can attach and post it', function () {
    [$owner] = reviewBrowserSetup();
    test()->actingAs($owner);

    $page = visit('/a/'.REVIEW_BROWSER_ARTIFACT_ID.'/review')
        ->resize(1280, 800)
        ->click("nav[aria-label='Review sections'] button:nth-child(2)")
        ->assertPresent('@review-frame');

    reviewFrameMessage($page, ['type' => 'artfct:review-ready'], fromFrameOrigin: false);
    reviewFrameMessage($page, ['type' => 'artfct:review-ready'], fromFrame: false);
    $page->assertMissing('@review-selection');

    reviewFrameMessage($page, ['type' => 'artfct:review-ready']);
    $page->assertSee('Select text on the page to comment on it.');

    reviewFrameMessage($page, reviewSelectionMessage('Forged by another origin'), fromFrameOrigin: false);
    $page->assertDontSee('Forged by another origin');
    reviewFrameMessage($page, reviewSelectionMessage('Forged by another window'), fromFrame: false);
    $page->assertDontSee('Forged by another window');
    reviewFrameMessage($page, reviewSelectionMessage('Too long '.str_repeat('x', 1000)));
    $page->assertDontSee('Too long');
    reviewFrameMessage($page, reviewSelectionMessage('Oversized context', str_repeat('y', 201)));
    $page->assertDontSee('Oversized context');
    reviewFrameMessage($page, ['type' => 'artfct:review-post', 'body' => 'Approved', 'selection' => ['quote' => 'Wrong type', 'prefix' => '', 'suffix' => '']]);
    $page->assertDontSee('Wrong type');

    reviewFrameMessage($page, reviewSelectionMessage('Revenue grew 12%', 'Rollout plan', 'in Q3.'));
    $page->assertSee('Revenue grew 12%');
    expect(ArtifactComment::query()->count())->toBe(0);

    $page->click('Comment on selection')->assertSee('Commenting on')->wait(0.3);
    expect(ArtifactComment::query()->count())->toBe(0);

    // A later message cannot swap what is attached to the comment being written.
    reviewFrameMessage($page, reviewSelectionMessage('in Q3.'));

    $page->fill('#review-comment', 'Check this figure.')
        ->click("#review-composer button[type='submit']")
        ->assertDontSee('Commenting on')
        ->assertNoJavaScriptErrors();

    $comment = ArtifactComment::query()->sole();
    expect($comment->quote)->toBe('Revenue grew 12%')
        ->and($comment->quote_suffix)->toBe('in Q3.')
        ->and($comment->body)->toBe('Check this figure.');
});
