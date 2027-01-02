<?php

namespace Database\Factories;

use App\Models\Review;
use App\Models\ReviewSeat;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewSeat>
 */
class ReviewSeatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_id' => Review::factory(),
            'label' => fake()->unique()->word(),
        ];
    }
}
