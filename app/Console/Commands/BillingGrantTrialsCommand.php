<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Billing\TeamTrialService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:grant-trials {--existing : Grant the one 90-day trial to existing people who never had one} {--dry-run : List who would get a trial without starting any} {--team=* : Limit to the owners of specific team ID(s) or slug(s)}')]
#[Description('Idempotently grant the one 90-day trial: Team on a team the person owns, otherwise Pro on their personal workspace (RUB-498)')]
class BillingGrantTrialsCommand extends Command
{
    public function handle(TeamTrialService $trials): int
    {
        if (! $this->option('existing')) {
            $this->error('Pass --existing to grant trials to current users who never had one.');

            return self::FAILURE;
        }

        $rawTeamOptions = (array) $this->option('team');

        /** @var list<string> $filters */
        $filters = array_values(array_filter(
            array_map(static fn (mixed $value): string => trim((string) $value), $rawTeamOptions),
            static fn (string $value): bool => $value !== '',
        ));

        if ($rawTeamOptions !== [] && $filters === []) {
            $this->error('Provide at least one non-empty --team value.');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $eligible = 0;

            $trials->eligibleUsersQuery($filters)->eachById(function (User $user) use ($trials, &$eligible): void {
                $target = $trials->backfillTarget($user);

                if ($target === null) {
                    return;
                }

                $eligible++;
                $plan = $target->is_personal ? 'Pro' : 'Team';
                $this->line("user #{$user->id} -> {$plan} trial on #{$target->id} {$target->slug}");
            });

            $this->info("Found {$eligible} eligible person(s).");

            return self::SUCCESS;
        }

        $result = $trials->grantToExistingUsers($filters);
        $this->info("Granted {$result['granted']} of {$result['eligible']} eligible trial(s).");

        if ($result['granted'] < $result['eligible']) {
            $this->warn(($result['eligible'] - $result['granted']).' trial(s) were not started; check logs for details.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
