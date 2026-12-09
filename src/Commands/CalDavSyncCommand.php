<?php

namespace Goldnead\StatamicBooking\Commands;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Goldnead\StatamicBooking\Native\CalDav\CalDavAlert;
use Goldnead\StatamicBooking\Native\CalDav\CalDavEventSync;
use Goldnead\StatamicBooking\Native\CalDav\CalDavSync;
use Goldnead\StatamicBooking\Native\CalDav\SyncCalDavEvent;
use Goldnead\StatamicBooking\Native\Calendars\ExternalCalendars;
use Illuminate\Console\Command;
use Throwable;

/**
 * The scheduled upkeep of the CalDAV connections: refresh the busy times, warn the host when they cannot
 * be trusted, and write whatever the queue missed (a retry that ran out, a worker that was down, a
 * connection made after the bookings).
 */
class CalDavSyncCommand extends Command
{
    /** Per run: a first connection with a long backlog is worked off over several runs. */
    private const CATCH_UP_LIMIT = 100;

    protected $signature = 'statamic:booking:caldav {--skip-calendar-list : Use the stored list of calendars}';

    protected $description = 'Refresh the CalDAV calendar lists and busy times and write missing booking events';

    public function handle(CalDavSync $busy, CalDavAlert $alert, CalDavEventSync $events): int
    {
        $accounts = CalDavConnection::accounts();
        if ($accounts->isEmpty()) {
            return self::SUCCESS;
        }

        $ok = true;

        foreach ($accounts as $account) {
            try {
                if (! $account->isConnected()) {
                    continue;
                }
                if (! $this->option('skip-calendar-list')) {
                    $ok = $busy->refreshCalendars($account) && $ok;
                }
                $ok = $busy->refresh($account->fresh() ?? $account) && $ok;
            } catch (Throwable $e) {
                // One account failing must not keep the others from being read.
                report($e);
                $ok = false;
            }
        }

        try {
            $alert->check();
        } catch (Throwable $e) {
            report($e);
        }

        $queued = 0;
        if (($target = CalDavCalendarEntry::target()) !== null) {
            $queued = $this->catchUp($events, $target);
        }

        $this->line(__('statamic-booking::cp.caldav_summary', ['ok' => $ok ? 1 : 0, 'queued' => $queued]));

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function catchUp(CalDavEventSync $events, CalDavCalendarEntry $target): int
    {
        $queued = 0;
        $seen = [];
        $dispatched = [];

        // Bookings that should be on the server and are not (or not as they are now).
        $query = Booking::query()->where('endpoint', 'like', 'native:%')->whereNotNull('event_type_id')
            ->whereIn('status', [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED, Booking::STATUS_REQUESTED])
            ->whereNull('cancelled_at')
            ->where('scheduled_at', '>=', UtcDateTime::format(CarbonImmutable::now()->subDay()));

        $mappings = CalDavEvent::query()->get()->keyBy('booking_external_id');

        foreach ($query->lazyById() as $booking) {
            $seen[$booking->external_id] = true;

            if ($events->isCurrent($booking, $mappings->get($booking->external_id), $target)) {
                continue;
            }

            if ($queued >= self::CATCH_UP_LIMIT) {
                return $queued;
            }

            SyncCalDavEvent::dispatch($booking->external_id);
            $dispatched[$booking->external_id] = true;
            $queued++;
        }

        // A mapping can outlive a cancellation, a failed write or even a removed booking.
        $rest = $mappings->keys()->reject(fn ($externalId) => isset($seen[$externalId]))->all();
        foreach (array_chunk($rest, 200) as $ids) {
            $bookings = Booking::query()->whereIn('external_id', $ids)->get()->keyBy('external_id');
            foreach ($ids as $externalId) {
                if ($queued >= self::CATCH_UP_LIMIT) {
                    return $queued;
                }
                $booking = $bookings->get($externalId);
                if ($booking === null || ! $events->isCurrent($booking, $mappings->get($externalId), $target)) {
                    SyncCalDavEvent::dispatch($externalId);
                    $dispatched[$externalId] = true;
                    $queued++;
                }
            }
        }

        foreach (ExternalCalendars::previousBookings('caldav') as $externalId) {
            if ($queued >= self::CATCH_UP_LIMIT) {
                break;
            }
            if (! isset($dispatched[$externalId])) {
                SyncCalDavEvent::dispatch($externalId);
                $dispatched[$externalId] = true;
                $queued++;
            }
        }

        return $queued;
    }
}
