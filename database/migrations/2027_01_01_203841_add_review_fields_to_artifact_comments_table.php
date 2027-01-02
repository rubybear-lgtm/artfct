<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('artifact_comments', function (Blueprint $table) {
            $table->foreignId('review_seat_id')->nullable()->constrained('review_seats')->nullOnDelete();
            $table->unsignedInteger('version')->nullable();
            $table->boolean('blocking')->default(false);
            $table->text('quote')->nullable();
            $table->string('quote_prefix')->nullable();
            $table->string('quote_suffix')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('artifact_comments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('review_seat_id');
            $table->dropColumn(['version', 'blocking', 'quote', 'quote_prefix', 'quote_suffix']);
        });
    }
};
