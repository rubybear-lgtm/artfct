<?php

namespace App\Services\Billing;

use App\Enums\BillingPrice;
use App\Enums\PaymentStatus;
use App\Enums\Plan;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Teams\TrialEndingSoon;
use App\Services\Analytics\ProductAnalytics;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * RUB-498: the 90-day trial is one per person and run by Artfct, with no
 * Stripe call and no Stripe customer. A personal workspace gets a Pro trial,
 * a team gets a Team trial. `users.trial_claimed_at` is the one-trial record;
 * when a team is made during a Pro trial the clock moves to the team.
 *
 * Trials started under RUB-529 still carry a Stripe subscription; those keep
 * their Stripe-aware expiry until they end.
 */
final class TeamTrialService
{
    public function __construct(
        private readonly BillingContract $billing,
        private readonly OrgLimitsWriter $limitsWriter,
        private readonly ProductAnalytics $analytics,
    ) {}

    public function canClaim(User $user): bool
    {
        return $user->trial_claimed_at === null && ! $user->isBot();
    }

    /**
     * Start the person's one trial on `$team`: Pro on a personal workspace,
     * Team on a team. Returns false when they already used it or the
     * workspace is not eligible.
     */
    public function start(Team $team, ?User $actor = null, string $source = 'web'): bool
    {
        $actor ??= $team->owner;

        if ($actor === null) {
            return false;
        }

        $started = DB::transaction(function () use ($team, $actor): ?Plan {
            $lockedUser = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            $lockedTeam = Team::query()->whereKey($team->id)->lockForUpdate()->first();

            if ($lockedUser === null || $lockedTeam === null || ! $this->canClaim($lockedUser)) {
                return null;
            }

            if (! $this->isEligibleWorkspace($lockedTeam)) {
                return null;
            }

            $plan = $lockedTeam->is_personal ? Plan::Pro : Plan::Team;

            $lockedTeam->forceFill([
                'plan' => $plan,
                'payment_status' => PaymentStatus::Active,
                'trial_started_at' => now(),
                'trial_ends_at' => now()->addDays($this->trialDays()),
                'trial_reminder_sent_at' => null,
            ])->save();

            $lockedUser->forceFill(['trial_claimed_at' => now()])->save();

            return $plan;
        });

        if ($started === null) {
            return false;
        }

        $team->refresh();
        $actor->refresh();
        $this->limitsWriter->push($team);
        $this->analytics->trialStarted($actor, $team, $source, $this->daysLeft($team), $started);

        return true;
    }

    /**
     * RUB-498: a team made during a Pro trial takes over the remaining days.
     * The new team becomes a Team trial that ends on the same date, and the
     * personal workspace goes back to Free. Nothing is deleted and no new
     * trial is claimed.
     */
    public function moveClock(Team $from, Team $to): bool
    {
        if ($from->is($to)) {
            return false;
        }

        $moved = DB::transaction(function () use ($from, $to): bool {
            $lockedById = Team::query()
                ->whereKey([$from->getKey(), $to->getKey()])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedFrom = $lockedById->get($from->getKey());
            $lockedTo = $lockedById->get($to->getKey());

            if ($lockedFrom === null || $lockedTo === null) {
                return false;
            }

            if (! $lockedFrom->is_personal || ! $this->isActive($lockedFrom) || ! $this->isEligibleWorkspace($lockedTo)) {
                return false;
            }

            $endsAt = $lockedFrom->trial_ends_at;
            $startedAt = $lockedFrom->trial_started_at;
            $reminderSentAt = $lockedFrom->trial_reminder_sent_at;

            $lockedFrom->forceFill([
                'plan' => Plan::Free,
                'trial_ends_at' => null,
                'trial_reminder_sent_at' => null,
            ])->save();

            $lockedTo->forceFill([
                'plan' => Plan::Team,
                'payment_status' => PaymentStatus::Active,
                'trial_started_at' => $startedAt,
                'trial_ends_at' => $endsAt,
                'trial_reminder_sent_at' => $reminderSentAt,
            ])->save();

            return true;
        });

        if (! $moved) {
            return false;
        }

        $from->refresh();
        $to->refresh();

        $this->limitsWriter->push($from);
        $this->limitsWriter->push($to);
        $this->analytics->trialStarted($to->owner, $to, 'conversion', $this->daysLeft($to), Plan::Team);

        return true;
    }

    /**
     * A personal workspace that held a running Pro trial has just become a
     * team: the same record keeps its end date and now grants Team.
     */
    public function convertRunningTrialToTeam(Team $team): void
    {
        $converted = DB::transaction(function () use ($team): bool {
            $locked = Team::query()->whereKey($team->getKey())->lockForUpdate()->first();

            if ($locked === null || ! $this->isActive($locked) || PlanGate::is($locked, Plan::Team)) {
                return false;
            }

            $locked->forceFill(['plan' => Plan::Team])->save();

            return true;
        });

        if (! $converted) {
            return;
        }

        $team->refresh();

        $this->limitsWriter->push($team);
        $this->analytics->trialStarted($team->owner, $team, 'conversion', $this->daysLeft($team), Plan::Team);
    }

    /**
     * A workspace can start or receive a trial only while it is Free and has
     * never held a subscription (a comped or paid workspace is left alone).
     */
    public function isEligibleWorkspace(Team $team): bool
    {
        return PlanGate::is($team, Plan::Free)
            && $team->stripe_subscription_id === null
            && $team->trial_ends_at === null;
    }

    private function trialDays(): int
    {
        return (int) config('billing.trial_days', 90);
    }

    public function isActive(Team $team): bool
    {
        return $team->trial_ends_at !== null
            && $team->trial_ends_at->isFuture()
            && PlanGate::isAny($team, Plan::Pro, Plan::Team);
    }

    public function expireIfDue(Team $team): bool
    {
        if ($team->trial_ends_at === null || $team->trial_ends_at->isFuture()) {
            return false;
        }

        if (! PlanGate::isAny($team, Plan::Pro, Plan::Team)) {
            return false;
        }

        return $this->expire($team, 'scheduler');
    }

    public function expire(Team $team, string $source = 'scheduler'): bool
    {
        if ($team->trial_started_at === null || $team->trial_ends_at === null) {
            return false;
        }

        if (PlanGate::is($team, Plan::Free)) {
            return false;
        }

        $trialPlan = $team->plan ?? Plan::Team;
        $subscriptionId = $team->stripe_subscription_id;
        if ($subscriptionId !== null) {
            try {
                $remote = $this->billing->getSubscription($subscriptionId);
            } catch (Throwable $exception) {
                // Fail closed: never delete a subscription we cannot classify.
                Log::warning('Could not inspect Stripe subscription during trial expire; leaving team unchanged.', [
                    'team_id' => $team->id,
                    'subscription' => $subscriptionId,
                    'exception' => $exception->getMessage(),
                ]);
                report($exception);

                return false;
            }

            $status = $remote['status'] ?? null;
            if (in_array($status, ['active', 'past_due', 'unpaid'], true)) {
                // Card added during trial: Stripe converted the same sub to paid
                // (or is collecting). Trust Stripe over local trial_ends_at —
                // never cancel or Free-drop a live subscription here.
                $this->applyStripeSubscriptionState(
                    $team,
                    $subscriptionId,
                    $status,
                    null,
                    $remote['lookup_key'] ?? null,
                );

                return false;
            }

            if ($status === 'trialing') {
                try {
                    $this->billing->deleteSubscription($subscriptionId);
                } catch (Throwable $exception) {
                    Log::warning('Could not delete Stripe trial subscription during expire.', [
                        'team_id' => $team->id,
                        'subscription' => $subscriptionId,
                        'exception' => $exception->getMessage(),
                    ]);
                    report($exception);
                }
            }
            // canceled / incomplete_expired / missing: local Free drop only.
        }

        $team->forceFill([
            'plan' => Plan::Free,
            'payment_status' => PaymentStatus::Active,
            'stripe_subscription_id' => null,
            'seats_billed' => null,
            'cancel_at_period_end' => false,
            'current_period_end' => null,
        ])->save();

        $this->limitsWriter->push($team);
        $this->recordTrialEndedAnalytics($team, $source, $trialPlan);

        return true;
    }

    public function recordTrialEndedAnalytics(Team $team, string $source, Plan $trialPlan): void
    {
        $this->analytics->trialEnded(null, $team, $source, $trialPlan);
    }

    /**
     * RUB-498 release backfill: people who never had a trial. Bots and
     * deactivated accounts are skipped.
     *
     * @param  list<string>|null  $teamFilters  Optional team IDs or slugs; limits to the owners of those teams.
     * @return Builder<User>
     */
    public function eligibleUsersQuery(?array $teamFilters = null): Builder
    {
        $query = User::query()
            ->whereNull('trial_claimed_at')
            ->where('is_bot', false)
            ->whereNull('deactivated_at')
            ->orderBy('id');

        if ($teamFilters !== null && $teamFilters !== []) {
            $ids = [];
            foreach ($teamFilters as $value) {
                if (ctype_digit($value) && filter_var($value, FILTER_VALIDATE_INT) !== false) {
                    $ids[] = (int) $value;
                }
            }

            $query->whereIn('id', Team::query()
                ->where(function (Builder $filtered) use ($ids, $teamFilters): void {
                    if ($ids !== []) {
                        $filtered->orWhereIn('id', $ids);
                    }
                    $filtered->orWhereIn('slug', $teamFilters);
                })
                ->whereNotNull('owner_user_id')
                ->select('owner_user_id'));
        }

        return $query;
    }

    /**
     * Where a backfilled trial lands: a team the person owns, else their
     * personal workspace. A person whose team is comped or paid is skipped,
     * as is a personal workspace that already pays.
     */
    public function backfillTarget(User $user): ?Team
    {
        $owned = Team::query()
            ->where('owner_user_id', $user->id)
            ->orderBy('is_personal')
            ->orderBy('id')
            ->get();

        $teams = $owned->where('is_personal', false);

        if ($teams->isNotEmpty()) {
            return $teams->first(fn (Team $team): bool => $this->isEligibleWorkspace($team));
        }

        $personal = $owned->firstWhere('is_personal', true) ?? $user->personalTeam();

        return $personal !== null && $this->isEligibleWorkspace($personal) ? $personal : null;
    }

    /**
     * @param  list<string>|null  $teamFilters  Optional team IDs or slugs to limit the grant to.
     * @return array{eligible: int, granted: int}
     */
    public function grantToExistingUsers(?array $teamFilters = null): array
    {
        $eligible = 0;
        $granted = 0;

        $this->eligibleUsersQuery($teamFilters)
            ->eachById(function (User $user) use (&$eligible, &$granted): void {
                $target = $this->backfillTarget($user);

                if ($target === null) {
                    return;
                }

                $eligible++;

                if ($this->start($target, $user, 'migration')) {
                    $granted++;
                }
            });

        return ['eligible' => $eligible, 'granted' => $granted];
    }

    public function markReminderSent(Team $team): void
    {
        if ($team->trial_reminder_sent_at !== null) {
            return;
        }

        $team->forceFill(['trial_reminder_sent_at' => now()])->save();

        $recipient = $team->owner ?? $team->firstAdmin();
        if ($recipient !== null) {
            $recipient->notify(new TrialEndingSoon($team, $this->daysLeft($team)));
        }
    }

    /**
     * Trials that end within the reminder window and have not been reminded.
     * Stripe-backed legacy trials get their reminder from Stripe's
     * `trial_will_end`, so they are left out here.
     *
     * @return Builder<Team>
     */
    public function dueForReminderQuery(): Builder
    {
        return Team::query()
            ->whereIn('plan', [Plan::Pro, Plan::Team])
            ->whereNull('stripe_subscription_id')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '>', now())
            ->where('trial_ends_at', '<=', now()->addDays((int) config('billing.trial_reminder_days', 7)))
            ->whereNull('trial_reminder_sent_at')
            ->orderBy('id');
    }

    public function daysLeft(Team $team): int
    {
        if ($team->trial_ends_at === null) {
            return 0;
        }

        $days = (int) ceil(now()->diffInDays($team->trial_ends_at, absolute: false));

        return max(0, $days);
    }

    /**
     * Mirror a Stripe subscription onto the team. `trialing` keeps Team +
     * trial_ends_at; `active` clears trial state and sets the plan from the
     * price lookup_key when present.
     */
    public function applyStripeSubscriptionState(
        Team $team,
        string $subscriptionId,
        string $status,
        ?int $trialEnd,
        ?string $lookupKey = null,
    ): void {
        $plan = $team->plan ?? Plan::Team;
        if (is_string($lookupKey) && $lookupKey !== '') {
            $price = BillingPrice::tryFromLookupKey($lookupKey);
            if ($price !== null) {
                $plan = $price->plan();
            }
        }

        if ($status === 'trialing') {
            $endsAt = $trialEnd !== null ? Carbon::createFromTimestamp($trialEnd) : $team->trial_ends_at;

            $team->forceFill([
                'plan' => Plan::Team,
                'payment_status' => PaymentStatus::Active,
                'stripe_subscription_id' => $subscriptionId !== '' ? $subscriptionId : $team->stripe_subscription_id,
                'trial_started_at' => $team->trial_started_at ?? now(),
                'trial_ends_at' => $endsAt,
                'seats_billed' => 1,
            ])->save();

            $this->limitsWriter->push($team);

            return;
        }

        if (in_array($status, ['active', 'past_due', 'unpaid'], true)) {
            if (! in_array($plan, [Plan::Pro, Plan::Team, Plan::Enterprise], true)) {
                $plan = Plan::Team;
            }

            $team->forceFill([
                'plan' => $plan,
                'payment_status' => $status === 'active' ? PaymentStatus::Active : PaymentStatus::PastDue,
                'stripe_subscription_id' => $subscriptionId !== '' ? $subscriptionId : $team->stripe_subscription_id,
                'trial_ends_at' => null,
                'seats_billed' => 1,
            ])->save();

            $this->limitsWriter->push($team);
        }
    }
}
