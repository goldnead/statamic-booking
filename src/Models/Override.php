<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable $date
 * @property list<array{string, string}> $ranges
 */
class Override extends Model
{
    protected $guarded = [];

    public function getTable(): string
    {
        return Booking::tableName().'_overrides';
    }

    public function setDateAttribute(string|\DateTimeInterface $date): void
    {
        $this->attributes['date'] = $this->asDateTime($date)->toDateString();
    }

    protected function casts(): array
    {
        return ['date' => 'immutable_date', 'ranges' => 'array'];
    }
}
