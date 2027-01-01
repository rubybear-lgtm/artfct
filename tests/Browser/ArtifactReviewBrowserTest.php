<?php

use App\Actions\Teams\CreateTeam;
use App\Contracts\ArtifactContentSource;
use App\Contracts\ArtifactDirectory;
use App\Enums\ReviewApp;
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
