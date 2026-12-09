<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Illuminate\Support\Facades\Log;
use Throwable;

/** The one door BookingService uses to tell the Google calendar that a booking changed. */
class GoogleCalendar
{
    /**
     * Queue the sync of one booking, to run once the surrounding transaction has committed
     * (immediately when there is none). Never throws: a missing table, an unreachable
     * queue or a Google problem must not touch the booking that was just made.
     */
    public static function booking(Booking $booking): void
    {
        if (! $booking->isNative()) {
            return;
        }

        try {
            if (! GoogleConnection::writes()) {
                return;
            }

            SyncGoogleEvent::dispatch($booking->external_id)->afterCommit();
        } catch (Throwable $e) {
            Log::warning('statamic-booking: the Google calendar sync could not be queued.', [
                'booking_external_id' => $booking->external_id,
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
