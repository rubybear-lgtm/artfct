<?php

namespace App\Http\Controllers\Teams;

use App\Enums\AuditEventType;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\UpdateTeamMemberRequest;
use App\Models\Team;
use App\Models\User;
use App\Services\Auth\OrgTokenRevoker;
use App\Services\Governance\AuditLogger;
use App\Services\Teams\LastAdminGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;

class TeamMemberController extends Controller
{
    /**
     * Update the specified team member's role.
     */
    public function update(UpdateTeamMemberRequest $request, Team $team, User $user, AuditLogger $auditLogger, OrgTokenRevoker $tokenRevoker): RedirectResponse
    {
        abort_if($user->is_bot, 404);
        Gate::authorize('updateMember', $team);

        $newRole = TeamRole::from($request->validated('role'));

        if ($newRole !== TeamRole::Admin) {
            app(LastAdminGuard::class)->ensureNotOwner($team, $user);
        }
        app(LastAdminGuard::class)->ensureAdminRemains($team, $user, $newRole);

        $membership = $team->memberships()->where('user_id', $user->id)->firstOrFail();
        $roleChanged = $membership->role !== $newRole;

        if ($roleChanged && ! $tokenRevoker->revokeForMember($team, $user)) {
            abort(503, __('Unable to revoke this member’s active credentials. No role change was applied. Please retry shortly.'));
        }

        $membership->update(['role' => $newRole]);

        $auditLogger->recordForRequest($request, AuditEventType::RoleChanged, $team, (string) $request->user()->id, "user:{$user->id} -> {$newRole->value}");

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member role updated.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Remove the specified team member.
     */
    public function destroy(Request $request, Team $team, User $user, AuditLogger $auditLogger, OrgTokenRevoker $tokenRevoker): RedirectResponse
    {
        abort_if($user->is_bot, 404);
        Gate::authorize('removeMember', $team);

        app(LastAdminGuard::class)->ensureNotOwner($team, $user);

        $memberCount = $team->memberships()->count();
        $memberRole = $team->memberships()->where('user_id', $user->id)->value('role');

        abort_if(
            $memberCount === 1 || ($memberRole === TeamRole::Admin->value && $team->memberships()->where('role', TeamRole::Admin->value)->count() === 1),
            403,
            __('The last admin cannot be removed from the team.'),
        );

        if (! $tokenRevoker->revokeForMember($team, $user)) {
            abort(503, __('Unable to revoke this member’s active credentials. No membership change was applied. Please retry shortly.'));
        }

        $team->memberships()->where('user_id', $user->id)->delete();
        $team->invitations()->whereRaw('lower(email) = ?', [Str::lower($user->email)])->whereNull('accepted_at')->delete();

        $auditLogger->recordForRequest($request, AuditEventType::MemberRemoved, $team, (string) $request->user()->id, "user:{$user->id}");

        if ($user->isCurrentTeam($team)) {
            $user->switchToPersonalTeam();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member removed.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }
}
