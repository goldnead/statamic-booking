<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Model;

/**
 * The Microsoft event that mirrors one booking.
 *
 * @property int $id
 * @property string $booking_external_id
 * @property int $microsoft_id The account whose calendar holds the event.
 * @property string|null $microsoft_event_id
 * @property string $transaction_id
 * @property array<string, mixed>|null $pending_payload
 * @property string $calendar_id
 * @property string $state_hash What was last sent, so an unchanged booking costs no API call.
 * @property CarbonImmutable|null $synced_at
 */
class MicrosoftEvent extends Model
{
    protected $fillable = ['booking_external_id', 'microsoft_id', 'microsoft_event_id', 'calendar_id', 'state_hash', 'synced_at', 'transaction_id', 'pending_payload'];

    protected $hidden = ['pending_payload'];

    public function getTable(): string
    {
        return Booking::tableName().'_microsoft_events';
    }

    protected function casts(): array
    {
        return ['synced_at' => UtcDateTime::class, 'pending_payload' => 'encrypted:array'];
    }
}
