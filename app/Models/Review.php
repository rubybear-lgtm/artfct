<?php

namespace App\Models;

use App\Enums\ReviewOutcome;
use Database\Factories\ReviewFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property string $artifact_id
 * @property string $question
 * @property int|null $starter_user_id
 * @property string $starter_actor_id
 * @property int $started_version
 * @property string|null $open_artifact_id
 * @property int|null $previous_review_id
 * @property ReviewOutcome|null $outcome
 * @property string|null $closing_note
 * @property int|null $closing_version
 * @property Carbon|null $closed_at
 * @property string|null $idempotency_key
 * @property int $watch_number
 */
#[Fillable(['public_id', 'team_id', 'artifact_id', 'question', 'starter_user_id', 'starter_actor_id', 'started_version', 'open_artifact_id', 'previous_review_id', 'outcome', 'closing_note', 'closing_version', 'closed_at', 'idempotency_key'])]
class Review extends Model
{
    /** @use HasFactory<ReviewFactory> */
    use HasFactory;

    public static function newPublicId(): string
    {
        return 'rev_'.Str::lower(Str::random(20));
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return HasMany<ReviewSeat, $this> */
    public function seats(): HasMany
    {
        return $this->hasMany(ReviewSeat::class)->orderBy('id');
    }

    /** @return HasMany<ReviewSignoff, $this> */
    public function signoffs(): HasMany
    {
        return $this->hasMany(ReviewSignoff::class)->orderBy('id');
    }

    protected function casts(): array
    {
        return [
            'outcome' => ReviewOutcome::class,
            'closed_at' => 'datetime',
            'closing_version' => 'integer',
            'started_version' => 'integer',
        ];
    }
}
