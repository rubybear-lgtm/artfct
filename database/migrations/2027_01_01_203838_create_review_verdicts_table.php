<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_verdicts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_seat_id')->constrained('review_seats')->cascadeOnDelete();
            // The seat's code_generation at submit time: a verdict from before a
            // seat reset stays on record and stops counting.
            $table->unsignedInteger('seat_generation');
            $table->unsignedInteger('version');
            $table->string('verdict');
            $table->text('summary');
            $table->string('monitoring');
            $table->string('idempotency_key');
            $table->timestamp('created_at');

            $table->unique(['review_seat_id', 'seat_generation', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_verdicts');
    }
};
