<?php

use App\Enums\AuthMode;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('an operator sets up a fresh deployment, signs out and signs back in', function () {
    config(['artfct.self_hosted' => true, 'artfct.setup_token' => 'readable-setup-token']);

    visit(route('login'))
        ->assertPathIs('/setup')
        ->fill('setup_token', 'readable-setup-token')
        ->fill('organization', 'Acme Health')
        ->fill('name', 'Ada Admin')
        ->fill('email', 'ada@acme.test')
        ->fill('password', 'correct horse battery')
        ->fill('password_confirmation', 'correct horse battery')
        ->press('Create admin account')
        ->assertPathContains('acme-health')
        ->assertNoJavaScriptErrors()
        ->navigate('/docs');

    Team::query()->where('slug', 'acme-health')->sole()->forceFill(['auth_mode' => AuthMode::Dual])->save();
    auth()->logout();
    session()->flush();

    visit(route('login'))
        ->assertSee('Continue with Acme Health')
        ->fill('email', 'ada@acme.test')
        ->fill('password', 'wrong password here')
        ->press('Log in with password')
        ->assertSee('That email and password do not match an account.')
        ->fill('password', 'correct horse battery')
        ->press('Log in with password')
        ->assertPathContains('acme-health')
        ->assertNoJavaScriptErrors();
});
