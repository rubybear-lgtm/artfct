<?php

namespace App\Services\SelfHosted;

use App\Actions\Teams\AcceptTeamInvitation;
use App\Models\ExternalIdentity;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\AuthKit\AuthKitProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lets an invited person join through the organization's identity provider,
 * which is the only way to get an account without WorkOS or a directory.
 *
 * The provider belongs to one organization, so it must not open an account
 * that already gives access to another one. An existing account is used only
 * when it belongs to no organization at all.
 */
final class InvitedSignUp
{
    public function __construct(private readonly AcceptTeamInvitation $acceptInvitation) {}

    /**
     * Returns whether the person is now a member of the team.
     */
    public function join(Request $request, Team $team, AuthKitProfile $profile): bool
    {
        if (! $profile->emailVerified) {
            return false;
        }

        $email = Str::lower($profile->email);

        return DB::transaction(function () use ($request, $team, $profile, $email): bool {
            $invitation = $team->invitations()
                ->whereRaw('lower(email) = ?', [$email])
                ->lockForUpdate()
                ->get()
                ->first(fn (TeamInvitation $invitation): bool => $invitation->isPending());

            if ($invitation === null) {
                return false;
            }

            // The provider's id for a person outlives their email address.
            $user = ExternalIdentity::query()->where('provider', $profile->provider)->where('external_id', $profile->externalId)->first()->user
                ?? User::query()->whereRaw('lower(email) = ?', [$email])->first();

            if ($user !== null && ($user->deactivated_at !== null || $user->isBot() || $user->teamMemberships()->exists())) {
                return false;
            }

            $user ??= User::query()->create([
                'name' => trim("{$profile->firstName} {$profile->lastName}") ?: $email,
                'email' => $email,
                'email_verified_at' => now(),
                'password' => null,
            ]);

            $this->acceptInvitation->handle($request, $user, $invitation);

            return true;
        });
    }
}
