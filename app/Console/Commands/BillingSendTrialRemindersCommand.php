<?php

namespace App\Console\Commands;

use App\Models\Team;
use App\Services\Billing\TeamTrialService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('billing:send-trial-reminders')]
#[Description('Email the owner of each Artfct-run Pro or Team trial that is about to end (RUB-498)')]
class BillingSendTrialRemindersCommand extends Command
{
    public function handle(TeamTrialService $trials): int
    {
        $sent = 0;
        $failed = 0;

        $trials->dueForReminderQuery()->each(function (Team $team) use ($trials, &$sent, &$failed): void {
            try {
                $trials->markReminderSent($team);
                $sent++;
            } catch (Throwable $exception) {
                $failed++;
                report($exception);
                $this->error("Failed to remind team {$team->slug}: {$exception->getMessage()}");
            }
        });

        $this->info("Sent {$sent} trial reminder(s). Failures: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
