<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('registration_and_org_creation_flow', function () {
    $page = visit('/login');

    $page->assertNoJavaScriptErrors()
        ->fill('email', 'browser-user@example.com')
        ->fill('name', 'Browser User')
        ->click('Continue with Google')
        ->assertSee('Who will use Artfct?')
        ->click('Start my 90-day trial')
        ->assertSee('What are you looking for?');

    $page->navigate('/settings/teams');

    $page->assertNoJavaScriptErrors()
        ->assertSee("Browser User's Team")
        ->click('Set up a team')
        ->fill('upgrade-name', 'Browser Org')
        ->click('Create team')
        ->assertSee('Browser Org');
});

test('console_pages_have_no_js_errors', function () {
    visit('/login')->assertNoJavaScriptErrors();
    visit('/')->assertNoJavaScriptErrors();

    // Console pages (requires authentication and team membership)
    $page = visit('/login');
    $page->assertNoJavaScriptErrors()
        ->fill('email', 'console-user@example.com')
        ->fill('name', 'Console User')
        ->click('Continue with Google')
        ->assertSee('Who will use Artfct?')
        ->click('Start my 90-day trial')
        ->assertSee('What are you looking for?');

    // Navigate to console
    $page->navigate('/settings/teams');
    $page->assertNoJavaScriptErrors();
});

test('admin_finds_artifact_by_repo_and_revokes_it', function () {
    $page = visit('/login');
    $page->assertNoJavaScriptErrors()
        ->fill('email', 'admin-user@example.com')
        ->fill('name', 'Admin User')
        ->click('Continue with Google')
        ->assertSee('Who will use Artfct?')
        ->click('Start my 90-day trial')
        ->assertSee('What are you looking for?');

    // The page now shows the team; navigate to console for that team
    // Since we're using the fake artifact directory, it will have test data
    $page->navigate('/settings/teams/admin-users-team/console?view=list');
    $page->assertNoJavaScriptErrors()
        ->assertSee('Dashboard HTML')
        ->assertSee('Active');

    // Filter by repo
    $page->click('[aria-label="Filter artifacts"]')->fill('repo_url', 'https://github.com/example/repo1')
        ->wait(1);
    $page->assertSee('Dashboard HTML');

    // Open the shared confirmation dialog, then confirm. Pest's browser driver
    // has no dialog API to accept a native confirm(), which is why the page
    // uses its own.
    $page->click('Revoke')
        ->wait(1)
        ->click('Revoke artifact')
        ->wait(1);

    // Verify the artifact is now marked as revoked
    $page->assertSee('Revoked');
});
