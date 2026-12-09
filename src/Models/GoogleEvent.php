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
 * @property int|null $google_id The account whose calendar holds the event.
 * @property string $google_event_id
 * @property string $calendar_id
 * @property string $state_hash What was last sent, so an unchanged booking costs no API call.
 * @property CarbonImmutable|null $synced_at
 */
class GoogleEvent extends Model
{
    protected $fillable = ['booking_external_id', 'google_id', 'google_event_id', 'calendar_id', 'state_hash', 'synced_at'];

    public function getTable(): string
    {
        return Booking::tableName().'_google_events';
    }

    protected function casts(): array
    {
        return ['synced_at' => UtcDateTime::class];
    }
}
