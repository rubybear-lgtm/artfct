<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AuthMode;
use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Services\AuthKit\AuthKitClientContract;
use App\Services\AuthKit\FakeAuthKitClient;
use App\Services\SelfHosted\FirstRunSetup;
use App\Support\SelfHosted;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use WorkOS\Resource\RadarStandaloneAssessRequestAction;
use WorkOS\Resource\UserManagementAuthenticationProvider;
use WorkOS\WorkOS as WorkOSSdk;

class AuthKitLoginController extends Controller
{
    /**
     * Show the login screen. When AuthKit is configured with real
     * credentials, this redirects straight to WorkOS's hosted UI (Google,
     * Microsoft, Apple, passkeys, Magic Auth). Otherwise it renders a
     * local dev/test login screen backed by FakeAuthKitClient.
     *
     * Optional `screen_hint` (sign-up or sign-in) and `login_hint` (an
     * email) query parameters open the hosted UI on the right screen with
     * the email filled in, as the invitation flow does.
     *
     * `staff=1` is how artfct staff reach the operator console (spec 17): the
     * hosted sign-in is scoped to the dedicated staff WorkOS organization, so
     * that organization's MFA policy applies and the callback can issue a
     * staff session, and the visitor lands on /ops afterwards. It does
     * nothing when no staff organization is configured.
     */
    public function __invoke(Request $request, FirstRunSetup $setup): Response|SymfonyResponse
    {
        if (SelfHosted::usesLocalSignIn()) {
            return $setup->isPending() ? redirect()->route('setup.show') : $this->localSignIn();
        }

        // Resolved only here, because without WorkOS settings it throws.
        return $this->workosSignIn($request, app(AuthKitClientContract::class));
    }

    private function workosSignIn(Request $request, AuthKitClientContract $client): Response|SymfonyResponse
    {
        $screenHint = in_array($request->query('screen_hint'), ['sign-up', 'sign-in'], true) ? $request->query('screen_hint') : null;
        $loginHint = filter_var($request->query('login_hint'), FILTER_VALIDATE_EMAIL) ?: null;
        $staffOrganizationId = $request->boolean('staff') ? config('services.workos.staff_organization_id') : null;
        $staffOrganizationId = is_string($staffOrganizationId) && $staffOrganizationId !== '' ? $staffOrganizationId : null;

        if ($client instanceof FakeAuthKitClient) {
            return Inertia::render('auth/login', ['loginHint' => $loginHint]);
        }

        $clientId = config('services.workos.client_id');

        if (! $clientId || ! config('services.workos.secret') || ! config('services.workos.redirect_url')) {
            throw new RuntimeException('WorkOS AuthKit is not configured.');
        }

        $workos = new WorkOSSdk(
            apiKey: (string) config('services.workos.secret'),
            clientId: (string) $clientId,
        );

        $encodedState = json_encode(['state' => Str::random(20)], JSON_THROW_ON_ERROR);
        // The SDK passes state as a string, and WorkOS returns it verbatim,
        // so the session holds the encoded form for the callback to match.
        $request->session()->put('authkit_state', $encodedState);

        if ($staffOrganizationId !== null) {
            $request->session()->put('url.intended', route('ops.tenants.index'));
        }

        // workos-php v9 types `screenHint` with the generated
        // RadarStandaloneAssessRequestAction enum ('sign-up' / 'sign-in').
        $url = $workos->userManagement()->getAuthorizationUrl(
            redirectUri: (string) config('services.workos.redirect_url'),
            screenHint: $screenHint !== null ? RadarStandaloneAssessRequestAction::from($screenHint) : null,
            loginHint: $loginHint,
            provider: UserManagementAuthenticationProvider::Authkit,
            state: $encodedState,
            organizationId: $staffOrganizationId,
        );

        return Inertia::location($url);
    }

    /**
     * The self-hosted page: email and password, and one button for each
     * organization that has turned SSO on.
     */
    private function localSignIn(): Response
    {
        return Inertia::render('auth/password-login', [
            'ssoTeams' => Team::query()
                ->where('is_personal', false)
                ->whereIn('auth_mode', [AuthMode::Dual, AuthMode::Polis])
                ->orderBy('name')
                ->get(['name', 'slug'])
                ->map(fn (Team $team): array => ['name' => $team->name, 'slug' => $team->slug]),
        ]);
    }
}
