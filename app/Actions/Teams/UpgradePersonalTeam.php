<?php

namespace App\Actions\Teams;

use App\Enums\Plan;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\OrgLimitsWriter;
use App\Services\Billing\PlanGate;
use App\Services\Billing\TeamTrialService;
use Illuminate\Support\Facades\DB;

class UpgradePersonalTeam
{
    public function __construct(
        private CreateTeam $createTeam,
        private TeamTrialService $trials,
        private OrgLimitsWriter $limitsWriter,
    ) {}

    /**
     * Turn the user's personal team into a regular team, keeping its artifacts,
     * and give them a fresh Free personal team so everyone always has one.
     *
     * RUB-498: a running Pro trial moves to the team as a Team trial with the
     * same end date. A paying Pro subscription moves to the new personal
     * workspace, so nothing is cancelled or charged twice. Otherwise the
     * person's one Team trial starts if they have not used it.
     */
    public function handle(User $user, Team $team, string $name): Team
    {
        $movedSubscription = null;

        $upgraded = DB::transaction(function () use ($user, $team, $name, &$movedSubscription) {
            $team->forceFill(['name' => $name, 'is_personal' => false])->save();

            $freshPersonal = $this->createTeam->handle($user, $user->name."'s Team", isPersonal: true);

            if ($this->holdsPaidPro($team)) {
                $this->moveProSubscription($team, $freshPersonal);
                $movedSubscription = $freshPersonal;
            }

            $user->switchTeam($team);

            return $team;
        });

        if ($movedSubscription !== null) {
            $this->limitsWriter->push($upgraded);
            $this->limitsWriter->push($movedSubscription);
        }

        $upgraded = $upgraded->fresh();

        if ($this->trials->isActive($upgraded)) {
            $this->trials->convertRunningTrialToTeam($upgraded);
        } else {
            $this->trials->start($upgraded, $user, 'web');
        }

        return $upgraded->fresh();
    }

    private function holdsPaidPro(Team $team): bool
    {
        return PlanGate::is($team, Plan::Pro) && $team->stripe_subscription_id !== null;
    }

    private function moveProSubscription(Team $from, Team $to): void
    {
        $billing = $from->only([
            'plan',
            'payment_status',
            'stripe_customer_id',
            'stripe_subscription_id',
            'seats_billed',
            'cancel_at_period_end',
            'current_period_end',
            'stripe_event_at',
        ]);

        // stripe_customer_id is unique, so release it before the new owner takes it.
        $from->forceFill([
            'plan' => Plan::Free,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
            'seats_billed' => null,
            'cancel_at_period_end' => false,
            'current_period_end' => null,
        ])->save();

        $to->forceFill($billing)->save();
    }
}
