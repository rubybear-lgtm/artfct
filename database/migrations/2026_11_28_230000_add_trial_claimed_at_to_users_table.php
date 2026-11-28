<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RUB-498: one 90-day trial per person. `trial_claimed_at` is the user-level
 * record that survives creating, converting, or leaving a workspace. People
 * whose team already had a trial (RUB-529) are marked so they never get a
 * second one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('trial_claimed_at')->nullable()->after('deactivated_at');
        });

        DB::table('teams')
            ->whereNotNull('trial_started_at')
            ->whereNotNull('owner_user_id')
            ->orderBy('id')
            ->each(function (object $team): void {
                DB::table('users')
                    ->where('id', $team->owner_user_id)
                    ->whereNull('trial_claimed_at')
                    ->update(['trial_claimed_at' => $team->trial_started_at]);
            });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('trial_claimed_at');
        });
    }
};
