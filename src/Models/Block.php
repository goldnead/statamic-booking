<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Concerns\BelongsToHost;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 */
class Block extends Model
{
    use BelongsToHost;

    protected $guarded = [];

    public function getTable(): string
    {
        return Booking::tableName().'_blocks';
    }

    protected function casts(): array
    {
        return ['starts_at' => UtcDateTime::class, 'ends_at' => UtcDateTime::class];
    }
}
