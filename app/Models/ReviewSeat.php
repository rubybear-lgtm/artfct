<?php

namespace App\Models;

use App\Enums\ReviewApp;
use App\Enums\ReviewMonitoring;
use Database\Factories\ReviewSeatFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $review_id
 * @property string $label
 * @property int $code_generation
 * @property string|null $joined_actor_id
 * @property int|null $joined_user_id
 * @property ReviewApp|null $app
 * @property string|null $stated_model
 * @property ReviewMonitoring $monitoring
 * @property Carbon|null $last_checked_in_at
 * @property Carbon|null $removed_at
 * @property-read Review $review
 */
#[Fillable(['review_id', 'label', 'code_generation', 'joined_actor_id', 'joined_user_id', 'app', 'stated_model', 'monitoring', 'last_checked_in_at', 'removed_at'])]
class ReviewSeat extends Model
{
    /** @use HasFactory<ReviewSeatFactory> */
    use HasFactory;

    protected $attributes = [
        'code_generation' => 1,
        'monitoring' => 'none_reported',
    ];

    /** @return BelongsTo<Review, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    /** @return HasMany<ReviewVerdict, $this> */
    public function verdicts(): HasMany
    {
        return $this->hasMany(ReviewVerdict::class);
    }

    /**
     * A seat a signed-in person took by commenting on the page. Agent joins
     * always record an app, so a seat with no app was never an agent's.
     */
    public function isPersonSeat(): bool
    {
        return $this->app === null && $this->joined_user_id !== null;
    }

    /** The newest verdict from whoever holds the seat now. */
    public function latestVerdict(): ?ReviewVerdict
    {
        return $this->verdicts()->where('seat_generation', $this->code_generation)->latest('id')->first();
    }

    protected function casts(): array
    {
        return [
            'code_generation' => 'integer',
            'app' => ReviewApp::class,
            'monitoring' => ReviewMonitoring::class,
            'last_checked_in_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }
}
