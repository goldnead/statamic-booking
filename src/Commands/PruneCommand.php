<?php

namespace Goldnead\StatamicBooking\Commands;

use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Statamic\Console\RunsInPlease;

class PruneCommand extends Command
{
    use RunsInPlease;

    protected $signature = 'statamic:booking:prune';

    protected $description = 'Delete bookings whose appointment is older than the configured retention';

    public function handle(): int
    {
        $days = config('statamic-booking.keep_days');

        if (! is_numeric($days)) {
            $this->components->warn('keep_days is not set, so nothing is ever deleted. A booking carries a name and an address; decide how long you keep them.');

            return self::SUCCESS;
        }

        $cutoff = now()->subDays((int) $days);

        // A NULL appointment time is not "never old". The recorder deliberately
        // keeps bookings whose time the provider sent unparseably, and those
        // rows carry a name and an address — `WHERE scheduled_at < x` skips
        // NULL, so without this they would be kept forever, against the very
        // promise this command exists to keep.
        $expired = Booking::query()
            ->where(function ($query) use ($cutoff): void {
                $query->where('scheduled_at', '<', UtcDateTime::format($cutoff))
                    ->orWhere(function ($query) use ($cutoff): void {
                        $query->whereNull('scheduled_at')->where('created_at', '<', $cutoff);
                    });
            });

        // The calendar mappings carry a queued request with the guest's data (name, address, answers)
        // and would send catch-up to "remove" an event of a booking that is gone on purpose.
        $deleted = 0;
        $expired->clone()->select('id', 'external_id', 'meta')->chunkById(200, function ($bookings) use (&$deleted): void {
            // A Zoom meeting that still exists (the booking was never cleaned up) is not found again once the row is gone:
            // its id is logged here so the host can delete it in Zoom. Ids only, never the join link.
            foreach ($bookings as $booking) {
                $zoomId = Conference::state($booking)['id'] ?? null;
                if (is_string($zoomId) && $zoomId !== '') {
                    Log::warning('statamic-booking: a booking with a Zoom meeting that still exists is pruned; the meeting stays in Zoom.', [
                        'booking_external_id' => $booking->external_id,
                        'zoom_meeting_id' => $zoomId,
                    ]);
                }
            }

            foreach (TargetCalendar::writers() as $writer) {
                $writer->forget($bookings->pluck('external_id')->filter()->values()->all());
            }
            $deleted += Booking::query()->whereKey($bookings->modelKeys())->delete();
        });

        $this->components->info($deleted === 0
            ? 'Nothing older than '.(int) $days.' days.'
            : $deleted.' booking(s) older than '.(int) $days.' days deleted.');

        return self::SUCCESS;
    }
}
