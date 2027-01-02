<?php

namespace App\Models;

use App\Enums\ReviewMonitoring;
use App\Enums\ReviewVerdictKind;
use Database\Factories\ReviewVerdictFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One submitted verdict. Rows are only ever added.
 *
 * @property int $id
 * @property int $review_seat_id
 * @property int $seat_generation
 * @property int $version
 * @property ReviewVerdictKind $verdict
 * @property string $summary
 * @property ReviewMonitoring $monitoring
 * @property string $idempotency_key
 * @property Carbon $created_at
 */
#[Fillable(['review_seat_id', 'seat_generation', 'version', 'verdict', 'summary', 'monitoring', 'idempotency_key'])]
class ReviewVerdict extends Model
{
    /** @use HasFactory<ReviewVerdictFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'seat_generation' => 'integer',
            'version' => 'integer',
            'verdict' => ReviewVerdictKind::class,
            'monitoring' => ReviewMonitoring::class,
        ];
    }
}
