<?php

namespace App\Models;

use App\Mcp\Support\McpTimestamp;
use Database\Factories\ArtifactCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $team_id
 * @property string $artifact_id
 * @property int|null $parent_id
 * @property string $author_user_id
 * @property string|null $author_name
 * @property string|null $author_agent
 * @property string $body
 * @property Carbon|null $resolved_at
 * @property string|null $resolved_by
 * @property int|null $review_seat_id
 * @property int|null $version
 * @property bool $blocking
 * @property string|null $quote
 * @property string|null $quote_prefix
 * @property string|null $quote_suffix
 * @property Carbon $created_at
 * @property-read ReviewSeat|null $reviewSeat
 */
#[Fillable(['team_id', 'artifact_id', 'parent_id', 'author_user_id', 'author_name', 'author_agent', 'body', 'resolved_at', 'resolved_by', 'review_seat_id', 'version', 'blocking', 'quote', 'quote_prefix', 'quote_suffix'])]
class ArtifactComment extends Model
{
    /** @use HasFactory<ArtifactCommentFactory> */
    use HasFactory;

    public const MAX_BODY_LENGTH = 4000;

    protected $casts = [
        'resolved_at' => 'datetime',
        'version' => 'integer',
        'blocking' => 'boolean',
    ];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<ReviewSeat, $this> */
    public function reviewSeat(): BelongsTo
    {
        return $this->belongsTo(ReviewSeat::class);
    }

    /**
     * The shape tools and pages return. The body is data written by other
     * people or agents and is marked as such wherever it is shown to a model.
     *
     * Replies inherit the root's resolved state when `$threadRoot` is passed
     * (RUB-515: include_resolved returns whole threads with one resolution).
     *
     * @return array<string, mixed>
     */
    public function toThreadItem(?self $threadRoot = null): array
    {
        $resolutionSource = $threadRoot ?? $this;

        $item = [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'author' => $this->author_name,
            'agent' => $this->author_agent,
            'body' => $this->body,
            'created_at' => McpTimestamp::format($this->created_at),
            'resolved' => $resolutionSource->resolved_at !== null,
            'resolved_at' => McpTimestamp::format($resolutionSource->resolved_at),
        ];

        if ($this->review_seat_id === null) {
            return $item;
        }

        return $item + ['review' => [
            'seat' => $this->reviewSeat?->label,
            'version' => $this->version,
            'blocking' => $this->blocking,
            'quote' => $this->quote,
            'quote_prefix' => $this->quote_prefix,
            'quote_suffix' => $this->quote_suffix,
        ]];
    }
}
