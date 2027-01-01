<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_seats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_id')->constrained('reviews')->cascadeOnDelete();
            $table->string('label');
            // The seat code is derived from this, never stored.
            $table->unsignedInteger('code_generation')->default(1);
            $table->string('joined_actor_id')->nullable();
            $table->foreignId('joined_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('app')->nullable();
            $table->string('stated_model')->nullable();
            $table->string('monitoring')->default('none_reported');
            $table->timestamp('last_checked_in_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['review_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_seats');
    }
};
