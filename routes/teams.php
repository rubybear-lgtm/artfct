<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ArtifactVersionController;
use App\Http\Controllers\ConsoleController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\Teams\AdminOverviewController;
use App\Http\Controllers\Teams\ArtifactPreviewController;
use App\Http\Controllers\Teams\AuditLogController;
use App\Http\Controllers\Teams\AuthenticationController;
use App\Http\Controllers\Teams\AuthModeController;
use App\Http\Controllers\Teams\BillingController;
use App\Http\Controllers\Teams\BotTeammateController;
use App\Http\Controllers\Teams\CollectionController;
use App\Http\Controllers\Teams\GovernanceController;
use App\Http\Controllers\Teams\GovernancePageController;
use App\Http\Controllers\Teams\InvitationLandingController;
use App\Http\Controllers\Teams\McpConnectionController;
use App\Http\Controllers\Teams\OrgTokenController;
use App\Http\Controllers\Teams\SearchPageController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\TeamDomainController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Teams\TeamMemberController;
use App\Http\Controllers\Teams\TeamOwnerController;
use App\Http\Controllers\WelcomeController;
use App\Http\Middleware\EnsureTeamMembership;
use App\Http\Middleware\EnsureTeamSignIn;
use Illuminate\Support\Facades\Route;

Route::get('invitations/{invitation}', [InvitationLandingController::class, 'show'])
    ->name('invitations.show');
Route::post('invitations/{invitation}/join', [InvitationLandingController::class, 'join'])->middleware('guest')->name('invitations.join');

Route::prefix('{current_team}')
    ->middleware(['auth', EnsureTeamSignIn::class, EnsureTeamMembership::class])
    ->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');
    });

// Every team-scoped route sits in this group, so the auth_mode sign-in check (RUB-458) applies to all of them.
Route::middleware(['auth', EnsureTeamSignIn::class])->group(function () {
    Route::get('onboarding/team', [OnboardingController::class, 'show'])->name('onboarding.team.show');
    Route::get('welcome', [WelcomeController::class, 'show'])->name('welcome.show');
    Route::post('welcome', [WelcomeController::class, 'store'])->name('welcome.store');

    Route::get('settings/account', [AccountController::class, 'show'])->name('account.show');
    Route::patch('settings/account', [AccountController::class, 'update'])->name('account.update');
    Route::delete('settings/account', [AccountController::class, 'destroy'])->name('account.destroy');

    Route::post('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
    Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'decline'])->name('invitations.decline');

    // Console routes (manually resolve team for 404 on cross-org access, not 403)
    Route::get('settings/teams/{team}/admin', AdminOverviewController::class)->name('teams.admin.show');
    Route::get('settings/teams/{team}/billing', [BillingController::class, 'show'])->name('teams.billing.show');
    Route::post('settings/teams/{team}/billing/cancel', [BillingController::class, 'cancel'])->name('teams.billing.cancel');
    Route::get('settings/teams/{team}/collections', [CollectionController::class, 'index'])->name('teams.collections.index');
    Route::post('settings/teams/{team}/collections', [CollectionController::class, 'store'])->name('teams.collections.store');
    Route::patch('settings/teams/{team}/collections/{collection}', [CollectionController::class, 'update'])->name('teams.collections.update');
    Route::post('settings/teams/{team}/collections/{collection}/artifacts', [CollectionController::class, 'addArtifact'])->name('teams.collections.artifacts.add');
    Route::delete('settings/teams/{team}/collections/{collection}/artifacts/{artifactId}', [CollectionController::class, 'removeArtifact'])->name('teams.collections.artifacts.remove');
    Route::post('settings/teams/{team}/collections/{collection}/pin', [CollectionController::class, 'pin'])->name('teams.collections.pin');
    Route::delete('settings/teams/{team}/collections/{collection}/pin', [CollectionController::class, 'unpin'])->name('teams.collections.unpin');
    Route::get('settings/teams/{team}/governance', [GovernancePageController::class, 'show'])->name('teams.governance.show');
    Route::post('settings/teams/{team}/governance/preview', [GovernancePageController::class, 'preview'])->name('teams.governance.preview');
    Route::post('settings/teams/{team}/governance/holds', [GovernancePageController::class, 'placeHold'])->name('teams.governance.holds.place');
    Route::delete('settings/teams/{team}/governance/holds/{artifactId}', [GovernancePageController::class, 'releaseHold'])->name('teams.governance.holds.release');
    Route::get('settings/teams/{team}/search', SearchPageController::class)->name('teams.search');
    Route::get('settings/teams/{team}/audit', [AuditLogController::class, 'index'])->name('teams.audit.index');
    Route::get('settings/teams/{team}/audit/export', [AuditLogController::class, 'export'])->name('teams.audit.export');
    Route::get('settings/teams/{team}/tokens', [OrgTokenController::class, 'index'])->name('teams.tokens.index');
    Route::get('settings/teams/{team}/mcp-connections', [McpConnectionController::class, 'index'])->name('teams.mcp-connections.index');

    Route::get('settings/teams/{team}/console', [ConsoleController::class, 'index'])->name('console.index');
    Route::post('settings/teams/{team}/console/templates/{template}/pull', [ConsoleController::class, 'pull'])->name('console.templates.pull');
    Route::get('settings/teams/{team}/console/artifacts/{artifactId}/open', [ConsoleController::class, 'open'])->name('console.open');
    Route::get('settings/teams/{team}/console/artifacts/{artifactId}/versions', [ArtifactVersionController::class, 'show'])->name('console.versions');
    Route::post('settings/teams/{team}/console/artifacts/{artifactId}/versions/{version}/restore', [ArtifactVersionController::class, 'restore'])->whereNumber('version')->name('console.versions.restore');
    Route::post('settings/teams/{team}/console/artifacts/{artifactId}/reindex', [ConsoleController::class, 'reindex'])->name('console.reindex');
    Route::patch('settings/teams/{team}/console/artifacts/{artifactId}/revoke', [ConsoleController::class, 'revoke'])->name('console.revoke');
    Route::get('settings/teams/{team}/console/export', [ConsoleController::class, 'export'])->name('console.export');

    // Session-authenticated, inert preview of one artifact. It lives outside
    // the membership middleware group on purpose: the controller resolves the
    // caller's own team and answers a foreign org with the same generic 404 as
    // a missing artifact, rather than a 403 that would confirm the org exists.
    Route::get('settings/teams/{team}/artifacts/{artifactId}/preview', ArtifactPreviewController::class)->name('teams.artifacts.preview');

    Route::get('settings/teams', [TeamController::class, 'index'])->name('teams.index');
    Route::post('settings/teams', [TeamController::class, 'store'])->middleware('throttle:team-creation')->name('teams.store');

    Route::middleware(EnsureTeamMembership::class)->group(function () {
        Route::get('settings/teams/{team}', [TeamController::class, 'edit'])->name('teams.edit');
        Route::patch('settings/teams/{team}', [TeamController::class, 'update'])->name('teams.update');
        Route::delete('settings/teams/{team}', [TeamController::class, 'destroy'])->name('teams.destroy');
        Route::post('settings/teams/{team}/upgrade', [TeamController::class, 'upgrade'])->middleware('throttle:team-creation')->name('teams.upgrade');
        Route::post('settings/teams/{team}/switch', [TeamController::class, 'switch'])->name('teams.switch');
        Route::patch('settings/teams/{team}/owner', TeamOwnerController::class)->name('teams.owner.update');
        Route::delete('settings/teams/{team}/leave', [TeamController::class, 'leave'])->name('teams.leave');

        Route::patch('settings/teams/{team}/members/{user}', [TeamMemberController::class, 'update'])->name('teams.members.update');
        Route::delete('settings/teams/{team}/members/{user}', [TeamMemberController::class, 'destroy'])->name('teams.members.destroy');

        Route::post('settings/teams/{team}/bots', [BotTeammateController::class, 'store'])->name('teams.bots.store');
        Route::post('settings/teams/{team}/bots/{user}/roll', [BotTeammateController::class, 'roll'])->name('teams.bots.roll');
        Route::post('settings/teams/{team}/bots/{user}/avatar', [BotTeammateController::class, 'updateAvatar'])->name('teams.bots.avatar');
        Route::delete('settings/teams/{team}/bots/{user}', [BotTeammateController::class, 'destroy'])->name('teams.bots.destroy');

        Route::post('settings/teams/{team}/invitations', [TeamInvitationController::class, 'store'])->middleware('throttle:invitations')->name('teams.invitations.store');
        Route::post('settings/teams/{team}/invitations/{invitation}/resend', [TeamInvitationController::class, 'resend'])->middleware('throttle:invitations')->name('teams.invitations.resend');
        Route::delete('settings/teams/{team}/invitations/{invitation}', [TeamInvitationController::class, 'destroy'])->name('teams.invitations.destroy');

        Route::get('settings/teams/{team}/authentication', [AuthenticationController::class, 'show'])->name('teams.authentication.show');
        Route::post('settings/teams/{team}/authentication/connection', [AuthenticationController::class, 'storeConnection'])->name('teams.authentication.connection.store');
        Route::delete('settings/teams/{team}/authentication/connection', [AuthenticationController::class, 'destroyConnection'])->name('teams.authentication.connection.destroy');
        Route::post('settings/teams/{team}/authentication/directory', [AuthenticationController::class, 'storeDirectory'])->name('teams.authentication.directory.store');
        Route::delete('settings/teams/{team}/authentication/directory', [AuthenticationController::class, 'destroyDirectory'])->name('teams.authentication.directory.destroy');
        Route::patch('settings/teams/{team}/auth-mode', [AuthModeController::class, 'update'])->name('teams.auth-mode.update');

        Route::patch('settings/teams/{team}/retention', [GovernanceController::class, 'updateRetention'])->name('teams.retention.update');

        Route::post('settings/teams/{team}/billing/trial', [BillingController::class, 'startTrial'])->name('teams.billing.trial');
        Route::post('settings/teams/{team}/billing/checkout', [BillingController::class, 'checkout'])->name('teams.billing.checkout');
        Route::post('settings/teams/{team}/billing/resume', [BillingController::class, 'resume'])->name('teams.billing.resume');
        Route::post('settings/teams/{team}/billing/portal', [BillingController::class, 'portal'])->name('teams.billing.portal');
        Route::patch('settings/teams/{team}/billing/hostname', [BillingController::class, 'updateHostname'])->name('teams.billing.hostname');

        Route::post('settings/teams/{team}/domains', [TeamDomainController::class, 'store'])->name('teams.domains.store');
        Route::post('settings/teams/{team}/domains/{domain}/verify', [TeamDomainController::class, 'verify'])->name('teams.domains.verify');
        Route::delete('settings/teams/{team}/domains/{domain}', [TeamDomainController::class, 'destroy'])->name('teams.domains.destroy');

        Route::post('settings/teams/{team}/tokens', [OrgTokenController::class, 'store'])->name('teams.tokens.store');
        Route::delete('settings/teams/{team}/tokens/{token}', [OrgTokenController::class, 'destroy'])->name('teams.tokens.destroy');
        Route::post('settings/teams/{team}/mcp-connections', [McpConnectionController::class, 'store'])->name('teams.mcp-connections.store');
        Route::post('settings/teams/{team}/mcp-connections/{connection}/reauthorize', [McpConnectionController::class, 'reauthorize'])->name('teams.mcp-connections.reauthorize');
        Route::delete('settings/teams/{team}/mcp-connections/{connection}', [McpConnectionController::class, 'destroy'])->name('teams.mcp-connections.destroy');
    });
});
