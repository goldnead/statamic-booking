<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Model;

/**
 * The CalDAV event that mirrors one booking.
 *
 * @property int $id
 * @property string $booking_external_id
 * @property int $caldav_id The account whose calendar holds the event.
 * @property string $calendar_url
 * @property string $uid
 * @property string $href The absolute address of the calendar object resource.
 * @property string|null $etag
 * @property string $state_hash What was last sent, so an unchanged booking costs no request.
 * @property CarbonImmutable|null $synced_at
 */
class CalDavEvent extends Model
{
    protected $fillable = ['booking_external_id', 'caldav_id', 'calendar_url', 'uid', 'href', 'etag', 'state_hash', 'synced_at'];

    public function getTable(): string
    {
        return Booking::tableName().'_caldav_events';
    }

    protected function casts(): array
    {
        return ['synced_at' => UtcDateTime::class];
    }
}
