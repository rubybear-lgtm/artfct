<?php

namespace App\Console\Commands;

use App\Services\Billing\TeamTrialService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:grant-trials {--existing : Grant a 90-day Team trial to existing free non-personal teams} {--dry-run : List eligible teams without starting trials} {--team=* : Limit to specific team ID(s) or slug(s)}')]
#[Description('Idempotently grant Stripe-backed Team trials to eligible free teams (RUB-529)')]
class BillingGrantTrialsCommand extends Command
{
    public function handle(TeamTrialService $trials): int
    {
        if (! $this->option('existing')) {
            $this->error('Pass --existing to grant trials to current free teams.');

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

        $eligible = $trials->eligibleFreeTeamsQuery($filters)->get();

        if ($this->option('dry-run')) {
            $this->info("Found {$eligible->count()} eligible team(s).");
            foreach ($eligible as $team) {
                $this->line("#{$team->id} {$team->slug} ({$team->name})");
            }

            return self::SUCCESS;
        }

        $granted = 0;
        foreach ($eligible as $team) {
            if ($trials->start($team, $team->owner, 'migration')) {
                $granted++;
            }
        }
        $this->info("Granted {$granted} of {$eligible->count()} eligible trial(s).");

        if ($granted < $eligible->count()) {
            $failed = $eligible->count() - $granted;
            $this->warn("{$failed} team(s) failed to start a trial; check logs for details.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
