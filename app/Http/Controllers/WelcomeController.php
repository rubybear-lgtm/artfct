<?php

namespace App\Http\Controllers;

use App\Actions\Teams\CreateTeam;
use App\Models\User;
use App\Rules\TeamName;
use App\Services\Billing\TeamTrialService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * RUB-498: the one signup question. "Just me" starts the person's 90-day Pro
 * trial on their personal workspace; "My team" creates a team and starts its
 * Team trial. Only the chosen trial starts. Invited people never see this
 * page; they start their trial from their personal workspace's billing page.
 */
class WelcomeController extends Controller
{
    public function show(Request $request, TeamTrialService $trials): Response|RedirectResponse
    {
        if (! $trials->canClaim($request->user())) {
            return $this->home($request->user());
        }

        return Inertia::render('welcome', [
            'trialDays' => (int) config('billing.trial_days', 90),
        ]);
    }

    public function store(Request $request, CreateTeam $createTeam, TeamTrialService $trials): RedirectResponse
    {
        $user = $request->user();

        if (! $trials->canClaim($user)) {
            return $this->home($user);
        }

        $submitted = $request->input('team_name');
        $request->merge(['team_name' => is_string($submitted) ? trim($submitted) : $submitted]);

        $validated = $request->validate([
            'choice' => ['required', 'in:me,team'],
            'team_name' => ['required_if:choice,team', 'nullable', 'string', 'min:2', 'max:255', new TeamName],
        ]);

        if ($validated['choice'] === 'team') {
            $team = $createTeam->handle($user, $validated['team_name']);

            return to_route('dashboard', ['current_team' => $team->slug]);
        }

        $personal = $user->personalTeam();

        if ($personal !== null) {
            $trials->start($personal, $user, 'signup');
            $user->switchTeam($personal);
        }

        return $this->home($user->fresh());
    }

    private function home(User $user): RedirectResponse
    {
        $team = $user->currentTeam ?? $user->personalTeam();

        return $team
            ? to_route('dashboard', ['current_team' => $team->slug])
            : to_route('teams.index');
    }
}
