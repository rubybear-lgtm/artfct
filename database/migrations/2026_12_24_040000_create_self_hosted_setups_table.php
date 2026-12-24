<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Records that first-run setup is done (RUB-692). It holds one row with
     * id 1, so the primary key decides which of two setup requests wins, and
     * setup stays closed even if every account is later removed.
     */
    public function up(): void
    {
        Schema::create('self_hosted_setups', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->timestamp('completed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('self_hosted_setups');
    }
};
