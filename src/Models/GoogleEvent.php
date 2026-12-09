<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Model;

/**
 * The Google event that mirrors one booking.
 *
 * @property int $id
 * @property string $booking_external_id
 * @property string $google_event_id
 * @property string $calendar_id
 * @property string $state_hash What was last sent, so an unchanged booking costs no API call.
 * @property CarbonImmutable|null $synced_at
 */
class GoogleEvent extends Model
{
    protected $guarded = [];

    public function getTable(): string
    {
        return Booking::tableName().'_google_events';
    }

    protected function casts(): array
    {
        return ['synced_at' => UtcDateTime::class];
    }
}
