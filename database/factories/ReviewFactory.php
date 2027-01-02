<?php

namespace Database\Factories;

use App\Models\Review;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Review>
 */
class ReviewFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'public_id' => Review::newPublicId(),
            'team_id' => Team::factory(),
            'artifact_id' => fake()->regexify('[a-z0-9]{13}'),
            'question' => fake()->sentence(),
            'starter_user_id' => User::factory(),
            'starter_actor_id' => fn (array $attributes): string => 'user:'.$attributes['starter_user_id'],
            'started_version' => 1,
            'open_artifact_id' => fn (array $attributes): string => $attributes['artifact_id'],
        ];
    }
}
