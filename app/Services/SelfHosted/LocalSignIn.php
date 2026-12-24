<?php

namespace App\Services\SelfHosted;

use App\Models\User;
use App\Support\TeamSignIn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finishes a local sign-in after the guard has logged the user in. A password
 * proves neither a staff nor an SSO sign-in, so both markers are dropped, and
 * a team that requires SSO still refuses this session.
 *
 * The browser loads the next page in full, because it can be one that is not
 * an Inertia page, such as the return address of an AI tool being connected.
 */
final class LocalSignIn
{
    public function start(Request $request, User $user): Response
    {
        $request->session()->regenerate();
        $request->session()->forget('staff_session');
        TeamSignIn::forgetPolisSignIns($request);

        $team = $user->currentTeam;

        if ($team !== null) {
            URL::defaults(['current_team' => $team->slug]);
        }

        $destination = redirect()->intended($team === null
            ? route('teams.index')
            : route('dashboard', ['current_team' => $team->slug]));

        return Inertia::location($destination->getTargetUrl());
    }
}
