<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_refresh_tokens', function (Blueprint $table): void {
            $table->foreignId('replaced_by_refresh_token_id')
                ->nullable()
                ->after('mcp_connection_id')
                ->constrained('oauth_refresh_tokens')
                ->nullOnDelete();
            $table->foreignId('replaced_by_org_token_id')
                ->nullable()
                ->after('replaced_by_refresh_token_id')
                ->constrained('org_tokens')
                ->nullOnDelete();
            $table->unsignedTinyInteger('unacknowledged_recovery_count')
                ->default(0)
                ->after('replaced_by_org_token_id');
        });
    }

    public function down(): void
    {
        Schema::table('oauth_refresh_tokens', function (Blueprint $table): void {
            $table->dropColumn('unacknowledged_recovery_count');
            $table->dropConstrainedForeignId('replaced_by_org_token_id');
            $table->dropConstrainedForeignId('replaced_by_refresh_token_id');
        });
    }
};
