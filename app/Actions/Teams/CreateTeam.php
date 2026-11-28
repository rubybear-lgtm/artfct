<?php

namespace App\Actions\Teams;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Rules\TeamSlug;
use App\Services\Billing\OrgLimitsWriter;
use App\Services\Billing\TeamTrialService;
use Illuminate\Support\Facades\DB;

class CreateTeam
{
    public function __construct(
        private OrgLimitsWriter $limitsWriter,
        private TeamTrialService $trials,
    ) {}

    /**
     * Create a new team and add the user as its admin.
     *
     * When `$slug` is given it is used verbatim (validated by the caller
     * against {@see TeamSlug}); otherwise one is derived from the name.
     *
     * RUB-498: a new team takes over a running Pro trial (the personal
     * workspace goes back to Free), otherwise starts the person's one Team
     * trial if they have not used it. After commit, quota limits are pushed
     * to the Worker.
     */
    public function handle(User $user, string $name, bool $isPersonal = false, ?string $slug = null): Team
    {
        $team = DB::transaction(function () use ($user, $name, $isPersonal, $slug) {
            $team = Team::create([
                'name' => $name,
                'is_personal' => $isPersonal,
                'slug' => $slug,
            ]);
            $team->forceFill(['owner_user_id' => $user->id])->save();

            $team->memberships()->create([
                'user_id' => $user->id,
                'role' => TeamRole::Admin,
            ]);

            $user->switchTeam($team);

            return $team;
        });

        if (! $isPersonal) {
            $personal = $user->personalTeam();

            $placed = ($personal !== null && $this->trials->moveClock($personal->fresh(), $team->fresh()))
                || $this->trials->start($team->fresh(), $user, 'web');

            if (! $placed) {
                $this->limitsWriter->push($team);
            }
            $team->refresh();
        } else {
            $this->limitsWriter->push($team);
        }

        return $team;
    }
}
