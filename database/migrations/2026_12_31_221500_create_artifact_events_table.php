<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_event_sequences', function (Blueprint $table) {
            $table->foreignId('team_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_seq')->default(0);
        });

        Schema::create('artifact_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('team_seq');
            $table->string('event_id', 64)->unique();
            $table->string('event_type', 64);
            $table->string('artifact_id', 128)->nullable();
            $table->string('actor_id', 128)->nullable();
            $table->json('payload');
            $table->string('visibility_snapshot', 32)->nullable();
            $table->unsignedBigInteger('owner_user_id')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['team_id', 'team_seq']);
            $table->index(['team_id', 'artifact_id', 'team_seq']);
            $table->index(['team_id', 'event_type', 'team_seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('artifact_events');
        Schema::dropIfExists('team_event_sequences');
    }
};
