<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * RUB-717: a chunk says which text it came from (the page or a closing
     * note) and the version that text was written against, so search can say
     * which version a matched passage belongs to.
     */
    public function up(): void
    {
        Schema::table('artifact_chunks', function (Blueprint $table) {
            $table->string('source', 20)->default('page');
            $table->unsignedInteger('source_version')->nullable();
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->unsignedInteger('closing_version')->nullable()->after('closed_at');
        });
    }

    public function down(): void
    {
        Schema::table('artifact_chunks', function (Blueprint $table) {
            $table->dropColumn(['source', 'source_version']);
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn('closing_version');
        });
    }
};
