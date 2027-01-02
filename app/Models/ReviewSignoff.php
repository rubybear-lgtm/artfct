<?php

namespace App\Models;

use Database\Factories\ReviewSignoffFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A person's approval of one version. Only a signed-in browser request may
 * write one; no MCP tool does.
 *
 * @property int $id
 * @property int $review_id
 * @property int $user_id
 * @property int $version
 * @property Carbon $created_at
 * @property-read User $user
 */
#[Fillable(['review_id', 'user_id', 'version'])]
class ReviewSignoff extends Model
{
    /** @use HasFactory<ReviewSignoffFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }
}
