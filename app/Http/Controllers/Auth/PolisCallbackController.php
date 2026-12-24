<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Teams\InvitationLandingController;
use App\Models\Team;
use App\Services\Identity\EnterpriseIdentityResolver;
use App\Services\Polis\PolisClientContract;
use App\Services\SelfHosted\InvitedSignUp;
use App\Support\SelfHosted;
use App\Support\TeamSignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Spec 10: exchanges a Polis (SAML/OIDC) authorization code for a
 * profile, resolves it against ONE org's members via
 * {@see EnterpriseIdentityResolver} (never creating a new user — see that
 * class for why), and logs the resolved user in. Without WorkOS, an invited
 * person joins here ({@see InvitedSignUp}). An unlinked login
 * redirects to the org's admin-linking screen instead of failing or
 * silently creating an account.
 */
class PolisCallbackController extends Controller
{
    public function __invoke(
        Request $request,
        string $team,
        PolisClientContract $client,
        EnterpriseIdentityResolver $resolver,
        InvitedSignUp $invitedSignUp,
    ): RedirectResponse {
        $code = $request->query('code');
        abort_if(! is_string($code) || $code === '', 400);

        // The state we stored before redirecting proves this callback answers a
        // sign-in this browser started (login CSRF), same as the AuthKit flow.
        $expected = $request->session()->pull('polis_state');
        $received = $request->query('state');

        abort_unless(
            is_string($expected) && $expected !== '' && is_string($received) && hash_equals($expected, $received),
            403,
            'Invalid sign-in state. Start again from the sign-in page.',
        );

        $organization = Team::query()->where('slug', $team)->firstOrFail();
        try {
            $profile = $client->authenticateWithCode($code, $organization->slug, 'artfct');
        } catch (\RuntimeException) {
            abort(403, 'Invalid or expired sign-in code.');
        }

        $result = $resolver->resolveOrgLogin($organization, $profile);

        if ($result->status === 'unlinked' && SelfHosted::usesLocalSignIn()) {
            try {
                if ($invitedSignUp->join($request, $organization, $profile)) {
                    $result = $resolver->resolveOrgLogin($organization, $profile);

                    // The invitation is accepted, so its page has nothing left to do.
                    if ($request->session()->pull(InvitationLandingController::ACCEPTING_SESSION_KEY) !== null) {
                        $request->session()->forget('url.intended');
                    }
                }
            } catch (ValidationException $exception) {
                return redirect()->route('login')->withErrors(['sso' => $exception->validator->errors()->first()]);
            }
        }

        if ($result->status === 'unlinked' && SelfHosted::usesLocalSignIn()) {
            return redirect()->route('login')->withErrors([
                'sso' => __('Your organization has not added you to Artfct yet. Ask an admin of :team to invite you, then try again.', ['team' => $organization->name]),
            ]);
        }

        if ($result->status === 'unlinked') {
            return redirect()
                ->route('teams.edit', ['team' => $organization->slug])
                ->with('toast', ['type' => 'error', 'message' => __('No account matched this SSO identity. An admin must link it manually.')]);
        }

        $user = $result->user;
        abort_if($user->deactivated_at !== null, 403, 'This account has been deactivated.');

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        // Only the staff WorkOS organization on the AuthKit path makes a staff
        // session (spec 17); a customer SSO sign-in never inherits one.
        $request->session()->forget('staff_session');

        // Proves this session signed in through the org's Polis IdP, which is the
        // only sign-in a `polis` team admits (RUB-458).
        TeamSignIn::recordPolisSignIn($request, $user, $organization);

        if (! $user->current_team_id) {
            $user->switchTeam($organization);
        }

        return redirect()->intended(route('dashboard', ['current_team' => $organization->slug]));
    }
}
