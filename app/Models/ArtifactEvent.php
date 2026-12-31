<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $team_id
 * @property int $team_seq
 * @property string $event_id
 * @property string $event_type
 * @property string|null $artifact_id
 * @property string|null $actor_id
 * @property array<string, mixed> $payload
 * @property string|null $visibility_snapshot
 * @property int|null $owner_user_id
 * @property Carbon $occurred_at
 * @property Carbon $created_at
 */
#[Fillable([
    'team_id',
    'team_seq',
    'event_id',
    'event_type',
    'artifact_id',
    'actor_id',
    'payload',
    'visibility_snapshot',
    'owner_user_id',
    'occurred_at',
])]
class ArtifactEvent extends Model
{
    public const UPDATED_AT = null;

    protected $casts = [
        'team_seq' => 'integer',
        'payload' => 'array',
        'owner_user_id' => 'integer',
        'occurred_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toFeedItem(): array
    {
        return [
            'event_id' => $this->event_id,
            'team_seq' => $this->team_seq,
            'event_type' => $this->event_type,
            'artifact_id' => $this->artifact_id,
            'actor_id' => $this->actor_id,
            'payload' => $this->payload,
            'occurred_at' => $this->occurred_at->toIso8601String(),
        ];
    }
}
