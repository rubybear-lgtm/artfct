<?php

use App\Actions\Teams\CreateTeam;
use App\Contracts\ArtifactDirectory;
use App\Models\Team;
use App\Models\User;
use App\Services\Artifacts\FakeArtifactDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * The console's version-history surface, exercised in a browser.
 *
 * The link and the rows are client-rendered from Inertia props, so only a
 * browser can prove the DOM: the console list shows History for a live
 * artifact and not for a revoked one, and the history page renders one row per
 * version with the current one marked and a Restore control on the others.
 * The props and the restore outcomes are asserted in
 * `Feature/Console/ArtifactVersionsTest.php`; this file covers only what the
 * props cannot.
 */

/** A 13-character base36 permanent id, matching ArtifactIdShape::isStable. */
const BROWSER_VERSIONED_ARTIFACT_ID = 'abc123def4567';

/** A 13-character base36 id for the withdrawn artifact. */
const BROWSER_REVOKED_ARTIFACT_ID = 'revoked123456';

function versioningBrowserUser(string $teamName = 'Version Users', string $email = 'version-user@example.com'): array
{
    $owner = User::factory()->create(['name' => 'Version User', 'email' => $email]);
    $team = app(CreateTeam::class)->handle($owner, $teamName);

    return [$team, $owner];
}

function seedVersionedConsoleArtifact(Team $team, User $owner, string $artifactId, bool $revoked, string $sharing = 'team'): void
{
    /** @var FakeArtifactDirectory $directory */
    $directory = app(ArtifactDirectory::class);
    $directory->seedArtifact([
        'id' => $artifactId,
        'org_id' => $team->slug,
        'user_id' => $owner->id,
        'sharing' => $sharing,
        'title' => 'Browser version history',
        'description' => 'Seeded for the console version-history browser tests.',
        'content_hash' => str_repeat('c', 64),
        'created_at' => now()->subDays(3)->toIso8601String(),
        'revoked_at' => $revoked ? now()->toIso8601String() : null,
        'provenance' => ['agent' => 'cursor', 'repo_url' => null, 'commit_sha' => null],
    ]);

    if ($revoked) {
        return;
    }

    $directory->seedVersions($artifactId, [
        [
            'version' => 3, 'created_at' => now()->subDay()->toIso8601String(),
            'created_by' => (string) $owner->id, 'agent' => 'claude-code',
            'title' => 'Browser version history v3', 'current' => true, 'restored_from' => null,
        ],
        [
            'version' => 2, 'created_at' => now()->subDays(2)->toIso8601String(),
            'created_by' => '999999', 'agent' => 'cursor',
            'title' => 'Browser version history v2', 'current' => false, 'restored_from' => null,
        ],
        [
            'version' => 1, 'created_at' => now()->subDays(3)->toIso8601String(),
            'created_by' => null, 'agent' => null,
            'title' => 'Browser version history v1', 'current' => false, 'restored_from' => null,
        ],
    ], 3);
}

function versioningConsoleUrl(Team $team): string
{
    return '/settings/teams/'.$team->slug.'/console?q=Browser+version+history&view=list';
}

test('the console lists History for a live artifact and not for a revoked one', function () {
    [$team, $owner] = versioningBrowserUser();
    seedVersionedConsoleArtifact($team, $owner, BROWSER_VERSIONED_ARTIFACT_ID, revoked: false);
    seedVersionedConsoleArtifact($team, $owner, BROWSER_REVOKED_ARTIFACT_ID, revoked: true);
    test()->actingAs($owner);

    visit(versioningConsoleUrl($team))
        ->assertNoJavaScriptErrors()
        ->assertSee('Browser version history')
        ->assertSee('Revoked')
        // The live row links to its version history...
        ->assertAttributeContains(
            '@artifact-history-'.BROWSER_VERSIONED_ARTIFACT_ID,
            'href',
            '/console/artifacts/'.BROWSER_VERSIONED_ARTIFACT_ID.'/versions',
        )
        // ...and the revoked row offers no History control at all.
        ->assertMissing('@artifact-history-'.BROWSER_REVOKED_ARTIFACT_ID);
});

test('the version history page renders one row per version with the current marked', function () {
    [$team, $owner] = versioningBrowserUser('Version Page Users', 'version-page@example.com');
    seedVersionedConsoleArtifact($team, $owner, BROWSER_VERSIONED_ARTIFACT_ID, revoked: false);
    test()->actingAs($owner);

    $page = visit('/settings/teams/'.$team->slug.'/console/artifacts/'.BROWSER_VERSIONED_ARTIFACT_ID.'/versions')
        ->assertNoJavaScriptErrors()
        ->assertSee('Version history')
        ->assertSee('Version 3')
        ->assertSee('Version 2')
        ->assertSee('Version 1')
        ->assertSee('Current')
        ->assertSee('Version User')
        ->assertSee('Unknown');

    // The View control addresses the exact version.
    $page->assertAttributeContains('@version-view-2', 'href', 'version=2');

    // The current version has no Restore control; the older ones do.
    expect($page->attribute('@version-restore-1', 'type'))->toBe('submit')
        ->and($page->attribute('@version-restore-2', 'type'))->toBe('submit');

    $page->assertMissing('@version-restore-3');
});

test('restoring_an_older_version_creates_a_new_current_version', function () {
    [$team, $owner] = versioningBrowserUser('Version Restore Users', 'version-restore@example.com');
    seedVersionedConsoleArtifact($team, $owner, BROWSER_VERSIONED_ARTIFACT_ID, revoked: false);
    test()->actingAs($owner);

    visit('/settings/teams/'.$team->slug.'/console/artifacts/'.BROWSER_VERSIONED_ARTIFACT_ID.'/versions')
        ->click('@version-restore-1')
        ->assertSee('Version 4')
        ->assertSee('Restored from version 1')
        ->assertMissing('@version-restore-4')
        ->assertVisible('@version-restore-3')
        ->assertNoJavaScriptErrors();

    $history = app(ArtifactDirectory::class)->listVersions($team->slug, BROWSER_VERSIONED_ARTIFACT_ID);
    expect($history['current_version'])->toBe(4)
        ->and($history['versions'][0]['restored_from'])->toBe(1);
});

test('a_restore_conflict_preserves_history_and_explains_the_retry', function () {
    [$team, $owner] = versioningBrowserUser('Version Conflict Users', 'version-conflict@example.com');
    seedVersionedConsoleArtifact($team, $owner, BROWSER_VERSIONED_ARTIFACT_ID, revoked: false);
    /** @var FakeArtifactDirectory $directory */
    $directory = app(ArtifactDirectory::class);
    $directory->failRestore(BROWSER_VERSIONED_ARTIFACT_ID, 'conflict');
    test()->actingAs($owner);

    visit('/settings/teams/'.$team->slug.'/console/artifacts/'.BROWSER_VERSIONED_ARTIFACT_ID.'/versions')
        ->click('@version-restore-1')
        ->assertSee('Someone else published a version at the same moment. Try again.')
        ->assertSee('Version 3')
        ->assertMissing('@version-restore-3')
        ->assertVisible('@version-restore-1')
        ->assertDontSee('Version 4')
        ->assertNoJavaScriptErrors();

    $history = $directory->listVersions($team->slug, BROWSER_VERSIONED_ARTIFACT_ID);
    expect($history['current_version'])->toBe(3)
        ->and($history['versions'])->toHaveCount(3);
});

test('restoring a public version displays its public audience and submits explicit confirmation', function () {
    [$team, $owner] = versioningBrowserUser('Public Restore Users', 'public-restore@example.com');
    seedVersionedConsoleArtifact($team, $owner, BROWSER_VERSIONED_ARTIFACT_ID, revoked: false, sharing: 'public');
    test()->actingAs($owner);

    visit('/settings/teams/'.$team->slug.'/console/artifacts/'.BROWSER_VERSIONED_ARTIFACT_ID.'/versions')
        ->assertSee('This artifact is public')
        ->assertSee('visible to anyone with the link')
        ->assertSee('Restore publicly')
        ->click('@version-restore-1')
        ->assertSee('Version 4')
        ->assertSee('Restored from version 1')
        ->assertNoJavaScriptErrors();

    $history = app(ArtifactDirectory::class)->listVersions($team->slug, BROWSER_VERSIONED_ARTIFACT_ID);
    expect($history['current_version'])->toBe(4);
});
