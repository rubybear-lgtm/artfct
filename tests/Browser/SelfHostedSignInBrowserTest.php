<?php

use App\Enums\AuthMode;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('an operator sets up a fresh deployment, signs out and signs back in', function () {
    config(['artfct.self_hosted' => true, 'artfct.setup_token' => 'readable-setup-token']);

    $page = visit(route('login'))
        ->assertPathIs('/setup')
        ->fill('setup_token', 'readable-setup-token')
        ->fill('organization', 'Acme Health')
        ->fill('name', 'Ada Admin')
        ->fill('email', 'ada@acme.test')
        ->fill('password', 'correct horse battery')
        ->fill('password_confirmation', 'correct horse battery')
        ->press('Create admin account')
        ->assertPathIs('/acme-health/dashboard')
        ->assertSee('Ada Admin')
        ->assertNoJavaScriptErrors();

    Team::query()->where('slug', 'acme-health')->sole()->forceFill(['auth_mode' => AuthMode::Dual])->save();
    $page->click('[aria-label="Account menu"]')
        ->click('Sign out')
        ->assertPathIs('/')
        ->navigate(route('login'))
        ->assertPathIs('/login')
        ->assertSee('Continue with Acme Health')
        ->fill('email', 'ada@acme.test')
        ->fill('password', 'wrong password here')
        ->press('Log in with password')
        ->assertSee('That email and password do not match an account.')
        ->fill('password', 'correct horse battery')
        ->press('Log in with password')
        ->assertPathIs('/acme-health/dashboard')
        ->assertSee('Ada Admin')
        ->assertNoJavaScriptErrors();
});
