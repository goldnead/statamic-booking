<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Concerns\BelongsToHost;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $host_id
 * @property string $label
 * @property string $url
 * @property bool $active
 * @property list<array{string, string}>|null $busy
 * @property CarbonImmutable|null $attempted_at
 * @property CarbonImmutable|null $fetched_at
 * @property string|null $last_error
 * @property string|null $etag
 * @property string|null $last_modified
 */
class Feed extends Model
{
    use BelongsToHost;

    protected $guarded = [];

    protected $hidden = ['url'];

    protected $attributes = ['active' => true];

    public function getTable(): string
    {
        return Booking::tableName().'_feeds';
    }

    protected function casts(): array
    {
        return [
            'url' => 'encrypted',
            'active' => 'boolean',
            'busy' => 'array',
            'fetched_at' => 'immutable_datetime',
            'attempted_at' => UtcDateTime::class,
        ];
    }
}
