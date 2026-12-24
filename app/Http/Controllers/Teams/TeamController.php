<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\CreateTeam;
use App\Actions\Teams\UpgradePersonalTeam;
use App\Enums\AuditEventType;
use App\Enums\HeardAboutSource;
use App\Enums\McpScope;
use App\Enums\OrgTokenKind;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\DeleteTeamRequest;
use App\Http\Requests\Teams\SaveTeamRequest;
use App\Models\Membership;
use App\Models\OrgToken;
use App\Models\Team;
use App\Models\User;
use App\Rules\TeamName;
use App\Services\Analytics\ProductAnalytics;
use App\Services\Auth\OrgTokenRevoker;
use App\Services\Billing\TeamEntitlements;
use App\Services\Governance\AuditLogger;
use App\Services\Sharing\OrgSettingsWriter;
use App\Services\Teams\LastAdminGuard;
use App\Support\SelfHosted;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    /**
     * Display a listing of the user's teams.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('teams/index', [
            'teams' => $user->toUserTeams(includeCurrent: true),
        ]);
    }

    /**
     * Store a newly created team.
     */
    public function store(SaveTeamRequest $request, CreateTeam $createTeam, AuditLogger $auditLogger, ProductAnalytics $analytics): RedirectResponse
    {
        $team = $createTeam->handle(
            $request->user(),
            $request->validated('name'),
            slug: $request->validated('slug'),
        );

        $this->applyHeardAbout($team, $request->validated('heard_about'), $request->validated('heard_about_other'), $analytics);

        $auditLogger->recordForRequest($request, AuditEventType::TeamCreated, $team, (string) $request->user()->id, $team->slug);
        $analytics->teamCreated($request->user(), $team->fresh(), 'web');

        Inertia::flash('toast', ['type' => 'success', 'message' => $team->trial_ends_at?->isFuture()
            ? __('Team created. Your 90-day Team trial is running.')
            : __('Team created.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Turn a personal team into a team, keeping its artifacts.
     */
    public function upgrade(Request $request, Team $team, UpgradePersonalTeam $upgradePersonalTeam, AuditLogger $auditLogger, ProductAnalytics $analytics): RedirectResponse
    {
        Gate::authorize('upgrade', $team);

        $submitted = $request->input('name');

        $request->merge(['name' => is_string($submitted) ? trim($submitted) : $submitted]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255', new TeamName],
            'heard_about' => ['nullable', 'string', Rule::in(HeardAboutSource::values())],
            'heard_about_other' => ['nullable', 'string', 'max:120'],
        ]);

        $team = $upgradePersonalTeam->handle($request->user(), $team, $validated['name']);

        $this->applyHeardAbout($team, $validated['heard_about'] ?? null, $validated['heard_about_other'] ?? null, $analytics);

        $auditLogger->recordForRequest($request, AuditEventType::TeamCreated, $team, (string) $request->user()->id, $team->slug);
        $analytics->teamUpgraded($request->user(), $team->fresh());

        Inertia::flash('toast', ['type' => 'success', 'message' => $team->trial_ends_at?->isFuture()
            ? __('Your workspace is now a team. Your 90-day Team trial is running.')
            : __('Your workspace is now a team.')]);

        return to_route('teams.billing.show', ['team' => $team->slug]);
    }

    private function applyHeardAbout(Team $team, ?string $heardAbout, ?string $heardAboutOther, ProductAnalytics $analytics): void
    {
        if ($heardAbout === null || $heardAbout === '') {
            return;
        }

        $other = $heardAbout === HeardAboutSource::Other->value
            ? $analytics->sanitizeHeardAboutOther($heardAboutOther)
            : null;

        $team->forceFill([
            'heard_about' => $heardAbout,
            'heard_about_other' => $other,
        ])->save();
    }

    /**
     * Show the team edit page.
     */
    public function edit(Request $request, Team $team): Response
    {
        $user = $request->user();
        $members = $team->members()->get();
        $activeBotLastFours = OrgToken::query()
            ->where('team_id', $team->id)
            ->where('kind', OrgTokenKind::Agent)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->whereIn('user_id', $members->where('is_bot', true)->pluck('id'))
            ->orderByDesc('id')
            ->get(['user_id', 'last_four'])
            ->unique('user_id')
            ->pluck('last_four', 'user_id');

        return Inertia::render('teams/edit', [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => $team->slug,
                'isPersonal' => $team->is_personal,
                'authMode' => $team->auth_mode->value,
                'plan' => ($team->plan ?? Plan::Free)->value,
                'ownerId' => $team->owner_user_id,
                'publicSharingAllowed' => $team->allowsPublicSharing(),
                'externalOriginsAllowed' => $team->allowsExternalOrigins(),
                'regulatedMode' => SelfHosted::isRegulatedMode(),
            ],
            'viewer' => [
                'id' => $user->id,
                'isOwner' => $team->owner_user_id !== null && $team->owner_user_id === $user->id,
                'canUpdateMember' => $user->can('updateMember', $team),
                'canRemoveMember' => $user->can('removeMember', $team),
                'canDelete' => $user->can('delete', $team),
                'canTransfer' => $user->can('transferOwnership', $team),
                'canLeave' => $user->can('leave', $team),
                'canUpgrade' => $user->can('upgrade', $team),
            ],
            'members' => $members->map(function (User $member) use ($activeBotLastFours) {
                /** @var Membership $membership */
                $membership = $member->getRelation('pivot');

                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'avatar' => $member->avatar ?? null,
                    'isBot' => $member->is_bot,
                    'role' => $membership->role->value,
                    'role_label' => $member->is_bot ? 'Bot' : $membership->role->label(),
                    'deactivated' => $member->deactivated_at !== null,
                    'agentTokenLastFour' => $member->is_bot
                        ? ($activeBotLastFours[$member->id] ?? null)
                        : null,
                ];
            }),
            'canAddBot' => TeamEntitlements::resolve($team, $user)->can(TeamEntitlements::USE_BOTS)
                && $user->can('create', [OrgToken::class, $team]),
            'entitlements' => TeamEntitlements::resolve($team, $user)->toArray(),
            'botScopeOptions' => McpScope::forRole($user->teamRole($team)),
            'botScopeLabels' => collect(McpScope::cases())
                ->mapWithKeys(fn (McpScope $scope): array => [$scope->value => $scope->label()])
                ->all(),
            'botDefaultScopes' => [
                McpScope::ArtifactsRead->value,
                McpScope::ArtifactsDeploy->value,
                McpScope::CollectionsRead->value,
                McpScope::UsageRead->value,
                McpScope::DataRead->value,
                McpScope::DataWrite->value,
            ],
            'mcpEndpoint' => url('/mcp'),
            'invitations' => $team->invitations()
                ->whereNull('accepted_at')
                ->get()
                ->map(fn ($invitation) => [
                    'code' => $invitation->code,
                    'email' => $invitation->email,
                    'role' => $invitation->role->value,
                    'role_label' => $invitation->role->label(),
                    'created_at' => $invitation->created_at->toISOString(),
                    'url' => route('invitations.show', $invitation),
                ]),
            'domains' => $team->domains()->get()->map(fn ($domain) => [
                'id' => $domain->id,
                'domain' => $domain->domain,
                'verification_token' => $domain->verification_token,
                'txt_record_name' => $domain->txtRecordName(),
                'verified_at' => $domain->verified_at?->toISOString(),
            ]),
            'permissions' => $user->toTeamPermissions($team),
            'availableRoles' => collect(TeamRole::cases())
                ->filter(fn (TeamRole $role) => $user->teamRole($team)?->canGrant($role))
                ->map(fn (TeamRole $role) => ['value' => $role->value, 'label' => $role->label()])
                ->values(),
        ]);
    }

    /**
     * Update the specified team.
     */
    public function update(SaveTeamRequest $request, Team $team, AuditLogger $auditLogger, OrgSettingsWriter $settingsWriter): RedirectResponse
    {
        Gate::authorize('update', $team);

        $previousName = $team->name;

        $team = DB::transaction(function () use ($request, $team) {
            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();

            $team->update(['name' => $request->validated('name')]);

            return $team;
        });

        if ($previousName !== $team->name) {
            $auditLogger->recordForRequest($request, AuditEventType::TeamRenamed, $team, (string) $request->user()->id, "{$previousName} -> {$team->name}");
        }

        if ($request->has('public_sharing_allowed') && ! $this->updatePublicSharing($request, $team, $settingsWriter, $auditLogger)) {
            return to_route('teams.edit', ['team' => $team->slug]);
        }

        if ($request->has('external_origins_allowed') && ! $this->updateExternalOrigins($request, $team, $settingsWriter, $auditLogger)) {
            return to_route('teams.edit', ['team' => $team->slug]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team updated.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Push the team's public-sharing setting to the Worker and, only once the
     * Worker has accepted it, mirror it locally and audit the change. Failing
     * closed matters here: the Worker is what serves or refuses a public link,
     * so a dropped push must leave the local setting as it was rather than
     * claim public links are off while they still resolve.
     */
    private function updatePublicSharing(SaveTeamRequest $request, Team $team, OrgSettingsWriter $settingsWriter, AuditLogger $auditLogger): bool
    {
        $allowed = $request->boolean('public_sharing_allowed');
        $previous = (bool) $team->public_sharing_allowed;

        if ($allowed && SelfHosted::isRegulatedMode()) {
            abort(422, 'Public links cannot be enabled in regulated mode.');
        }

        if ($allowed === $previous) {
            return true;
        }

        $downgraded = $settingsWriter->pushPublicSharing($team, $allowed);

        if ($downgraded === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __("Couldn't update public links. Try again.")]);

            return false;
        }

        $team->forceFill(['public_sharing_allowed' => $allowed])->save();

        // Turning public sharing off downgrades every public artifact to team.
        // Each of those is a sharing change the admin caused, so each gets its
        // own row rather than one aggregate nobody can trace to an artifact.
        if (! $allowed) {
            foreach ($downgraded as $artifactId) {
                $auditLogger->recordForRequest(
                    $request,
                    AuditEventType::ArtifactSharingChanged,
                    $team,
                    (string) $request->user()->id,
                    "artifact:{$artifactId} public->team (public sharing turned off)",
                );
            }
        }

        $auditLogger->recordForRequest(
            $request,
            AuditEventType::PublicSharingChanged,
            $team,
            (string) $request->user()->id,
            'public_sharing_allowed '.($previous ? 'on' : 'off').' -> '.($allowed ? 'on' : 'off'),
        );

        return true;
    }

    private function updateExternalOrigins(SaveTeamRequest $request, Team $team, OrgSettingsWriter $settingsWriter, AuditLogger $auditLogger): bool
    {
        $allowed = $request->boolean('external_origins_allowed');
        $previous = (bool) ($team->external_origins_allowed ?? true);

        if ($allowed && SelfHosted::isRegulatedMode()) {
            abort(422, 'External origins cannot be enabled in regulated mode.');
        }

        if ($allowed === $previous) {
            return true;
        }

        if (! $settingsWriter->pushExternalOrigins($team, $allowed)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __("Couldn't update external origins. Try again.")]);

            return false;
        }

        $team->forceFill(['external_origins_allowed' => $allowed])->save();

        $auditLogger->recordForRequest(
            $request,
            AuditEventType::TeamPreferenceChanged,
            $team,
            (string) $request->user()->id,
            'external_origins_allowed '.($previous ? 'on' : 'off').' -> '.($allowed ? 'on' : 'off'),
        );

        return true;
    }

    /**
     * Switch the user's current team.
     */
    public function switch(Request $request, Team $team): RedirectResponse
    {
        abort_unless($request->user()->belongsToTeam($team), 403);

        $request->user()->switchTeam($team);

        return to_route('dashboard', ['current_team' => $team->slug]);
    }

    /**
     * Leave the specified team.
     */
    public function leave(Request $request, Team $team, AuditLogger $auditLogger, OrgTokenRevoker $tokenRevoker): RedirectResponse
    {
        Gate::authorize('leave', $team);

        $user = $request->user();

        app(LastAdminGuard::class)->ensureNotOwner($team, $user);
        app(LastAdminGuard::class)->ensureAdminRemains($team, $user);

        $fallbackTeam = $user->isCurrentTeam($team)
            ? $user->fallbackTeam($team)
            : null;

        if (! $tokenRevoker->revokeForMember($team, $user)) {
            abort(503, __('Unable to revoke your active credentials. You are still a team member. Please retry shortly.'));
        }

        $team->memberships()->where('user_id', $user->id)->delete();

        $auditLogger->recordForRequest($request, AuditEventType::MemberLeft, $team, (string) $user->id, "user:{$user->id}");

        if ($fallbackTeam) {
            $user->switchTeam($fallbackTeam);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('You left the team ":name"', ['name' => $team->name])]);

        return to_route('teams.index');
    }

    /**
     * Delete the specified team.
     */
    public function destroy(DeleteTeamRequest $request, Team $team, AuditLogger $auditLogger, OrgTokenRevoker $tokenRevoker): RedirectResponse
    {
        $user = $request->user();
        $fallbackTeam = $user->isCurrentTeam($team)
            ? $user->fallbackTeam($team)
            : null;

        $tokens = $team->orgTokens()->where('expires_at', '>', now())->get();
        if (! $tokenRevoker->denylistTokens($tokens)) {
            abort(503, __('Unable to revoke this team’s active credentials. The team was not deleted. Please retry shortly.'));
        }

        $team->orgTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $auditLogger->recordForRequest($request, AuditEventType::TeamDeleted, $team, (string) $user->id, $team->slug);

        DB::transaction(function () use ($user, $team) {
            User::where('current_team_id', $team->id)
                ->where('id', '!=', $user->id)
                ->each(fn (User $affectedUser) => $affectedUser->switchTeam($affectedUser->personalTeam()));

            $team->invitations()->delete();
            $team->memberships()->delete();
            $team->delete();
        });

        if ($fallbackTeam) {
            $user->switchTeam($fallbackTeam);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team deleted.')]);

        return to_route('teams.index');
    }
}
