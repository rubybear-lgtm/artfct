<?php

namespace Database\Factories;

use App\Enums\ReviewMonitoring;
use App\Enums\ReviewVerdictKind;
use App\Models\ReviewSeat;
use App\Models\ReviewVerdict;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewVerdict>
 */
class ReviewVerdictFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_seat_id' => ReviewSeat::factory(),
            'seat_generation' => 1,
            'version' => 1,
            'verdict' => ReviewVerdictKind::Approve,
            'summary' => fake()->sentence(),
            'monitoring' => ReviewMonitoring::NoneReported,
            'idempotency_key' => fake()->uuid(),
        ];
    }
}
