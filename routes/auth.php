<?php

use App\Http\Controllers\Auth\AuthKitCallbackController;
use App\Http\Controllers\Auth\AuthKitDevLoginController;
use App\Http\Controllers\Auth\AuthKitLoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\PasswordLoginController;
use App\Http\Controllers\Auth\PolisCallbackController;
use App\Http\Controllers\Auth\PolisLoginController;
use App\Http\Controllers\Auth\SelfHostedSetupController;
use Illuminate\Support\Facades\Route;

Route::middleware(['guest', 'throttle:auth'])->group(function () {
    Route::get('login', AuthKitLoginController::class)->name('login');
    Route::get('authenticate', AuthKitCallbackController::class)->name('authenticate');

    // Self-hosted deployments without WorkOS (RUB-692). Registered everywhere
    // for the same reason as the dev login below; the controllers answer 404
    // unless local sign-in is on.
    Route::get('setup', [SelfHostedSetupController::class, 'show'])->name('setup.show');
    Route::post('setup', [SelfHostedSetupController::class, 'store'])->name('setup.store');
    Route::post('login', PasswordLoginController::class)->middleware('throttle:password-login')->name('login.password');

    Route::get('teams/{team}/sso/login', PolisLoginController::class)->name('sso.login');
    Route::get('teams/{team}/sso/authenticate', PolisCallbackController::class)->name('sso.authenticate');

    // Dev/test-only stand-in for WorkOS's hosted login screen. The route is
    // registered in every environment, because the login page imports its
    // generated Wayfinder action and a production build fails if the route is
    // missing when the actions are generated (it broke the first production
    // deploy). The controller answers 404 in production and unless dev login is
    // switched on, so it is never usable there.
    Route::post('authkit/dev-login', AuthKitDevLoginController::class)->name('authkit.dev-login');
});

Route::post('logout', LogoutController::class)
    ->middleware(['auth'])->name('logout');
