<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A deployment without an embedding model stores chunks for full-text search
     * only. The SQLite stand-in column is already nullable.
     */
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE artifact_chunks ALTER COLUMN embedding DROP NOT NULL');
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE artifact_chunks ALTER COLUMN embedding SET NOT NULL');
        }
    }
};
