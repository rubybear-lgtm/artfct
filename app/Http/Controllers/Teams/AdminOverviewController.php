<?php

namespace App\Http\Controllers\Teams;

use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\McpConnection;
use App\Services\Billing\MemberCap;
use App\Models\Team;
use App\Services\Billing\PlanGate;
use App\Services\Billing\TeamEntitlements;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The admin's home for a team: the one place that gathers members, plan,
 * connected tools and the admin-only settings. Teammates (members and
 * viewers) get a 403; anyone outside the team gets the same 404 as a
 * missing team.
 */
class AdminOverviewController extends Controller
{
    public function __invoke(Request $request, Team $team): Response
    {
        abort_unless($request->user()->belongsToTeam($team), 404);
        TeamEntitlements::resolve($team, $request->user())->assertCan(TeamEntitlements::VIEW_ADMIN);

        return Inertia::render('teams/admin', [
            'team' => [
                'slug' => $team->slug,
                'name' => $team->name,
                'plan' => ($team->plan ?? Plan::Free)->value,
                'isEnterprise' => PlanGate::isEnterprise($team),
            ],
            'members' => [
                'total' => MemberCap::humanMemberCount($team),
                'bots' => $team->memberships()
                    ->whereHas('user', fn ($query) => $query->where('is_bot', true))
                    ->count(),
                'admins' => $team->memberships()->where('role', TeamRole::Admin->value)->count(),
            ],
            'pendingInvitations' => $team->invitations()->whereNull('accepted_at')->count(),
            'connections' => [
                'active' => McpConnection::query()->where('team_id', $team->id)->active()->count(),
                'total' => McpConnection::query()->where('team_id', $team->id)->count(),
            ],
        ]);
    }
}
