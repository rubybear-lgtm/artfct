<?php

namespace App\Console\Commands;

use App\Enums\AuditEventType;
use App\Enums\AuthMode;
use App\Models\User;
use App\Services\Governance\AuditLogger;
use App\Support\SelfHosted;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The way back in when a self-hosted admin forgot the password or the identity
 * provider is down. Whoever can run it already controls the server.
 */
#[Signature('self-hosted:recover-admin {email : The email of an existing organization admin} {--generate : Create a password and print it instead of asking for one}')]
#[Description('Set a new password for a self-hosted admin and let their organizations sign in without SSO again')]
class SelfHostedRecoverAdminCommand extends Command
{
    public function handle(AuditLogger $auditLogger): int
    {
        if (! SelfHosted::usesLocalSignIn()) {
            $this->components->error('This deployment does not use local sign-in.');

            return self::FAILURE;
        }

        $user = User::query()
            ->where('email', Str::lower(trim((string) $this->argument('email'))))
            ->where('is_bot', false)
            ->whereNull('deactivated_at')
            ->first();

        if ($user === null || ! $user->adminTeams()->exists()) {
            $this->components->error('No active organization admin has that email address.');

            return self::FAILURE;
        }

        $password = $this->option('generate') ? Str::password(24) : (string) $this->secret('New password');
        $validator = Validator::make(['password' => $password], ['password' => ['required', SelfHosted::passwordRule()]]);

        if ($validator->fails()) {
            $this->components->error($validator->errors()->first());

            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $password, $auditLogger): void {
            $user->forceFill(['password' => $password, 'remember_token' => null])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();

            foreach ($user->adminTeams()->get() as $team) {
                $previous = $team->auth_mode;

                if ($previous === AuthMode::Polis) {
                    $team->forceFill(['auth_mode' => AuthMode::Dual])->save();
                }

                $auditLogger->record(
                    AuditEventType::AuthModeChanged,
                    $team,
                    'operator',
                    "user:{$user->id}",
                    'internal',
                    'self-hosted:recover-admin',
                    reason: "{$previous->value} -> {$team->auth_mode->value}, admin password reset",
                );
            }
        });

        $this->components->info("Password changed for {$user->email}. Their browser sessions were ended.");

        if ($this->option('generate')) {
            $this->line($password);
        }

        return self::SUCCESS;
    }
}
