<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->string('public_id')->unique();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('artifact_id');
            $table->text('question');
            $table->foreignId('starter_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('starter_actor_id');
            $table->unsignedInteger('started_version');
            // The artifact id while the review is open, null once closed, so the
            // database refuses a second open review on one page.
            $table->string('open_artifact_id')->nullable();
            $table->foreignId('previous_review_id')->nullable()->constrained('reviews')->nullOnDelete();
            $table->string('outcome')->nullable();
            $table->text('closing_note')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->timestamps();

            $table->unique(['team_id', 'open_artifact_id']);
            $table->unique(['team_id', 'starter_actor_id', 'idempotency_key']);
            $table->index(['team_id', 'artifact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
