<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** The one door BookingService uses to tell the Google calendar that a booking changed. */
class GoogleCalendar
{
    /**
     * Queue the sync of one booking, to run once the surrounding transaction has committed
     * (immediately when there is none). Never throws: a missing table, an unreachable
     * queue or a Google problem must not touch the booking that was just made.
     *
     * Even the look at the connection waits for the commit: a failing query inside the
     * booking transaction would poison it on PostgreSQL, and the commit would turn into a rollback.
     */
    public static function booking(Booking $booking): void
    {
        if (! $booking->isNative()) {
            return;
        }

        $externalId = $booking->external_id;

        DB::afterCommit(function () use ($externalId): void {
            try {
                if (! GoogleCalendarEntry::writes()) {
                    return;
                }

                $pending = SyncGoogleEvent::dispatch($externalId);

                // On the sync queue the job would run inside the guest's request, and Google may be slow:
                // let the response go out first. (A real queue worker has no such problem.)
                if (config('queue.connections.'.config('queue.default').'.driver') === 'sync' && ! app()->runningInConsole()) {
                    $pending->afterResponse();
                }
            } catch (Throwable $e) {
                Log::warning('statamic-booking: the Google calendar sync could not be queued.', [
                    'booking_external_id' => $externalId,
                    'exception' => $e->getMessage(),
                ]);
            }
        });
    }
}
