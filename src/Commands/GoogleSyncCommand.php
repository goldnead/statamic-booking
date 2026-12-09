<?php

namespace Goldnead\StatamicBooking\Commands;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Native\Google\GoogleAlert;
use Goldnead\StatamicBooking\Native\Google\GoogleEventSync;
use Goldnead\StatamicBooking\Native\Google\GoogleSync;
use Goldnead\StatamicBooking\Native\Google\SyncGoogleEvent;
use Illuminate\Console\Command;
use Throwable;

/**
 * The scheduled upkeep of the Google connection: refresh the busy times, warn the
 * host when they cannot be trusted, and write whatever the queue missed (a retry
 * that ran out, a worker that was down, a connection made after the bookings).
 */
class GoogleSyncCommand extends Command
{
    /** Per run: a first connection with a long backlog is worked off over several runs. */
    private const CATCH_UP_LIMIT = 100;

    protected $signature = 'statamic:booking:google';

    protected $description = 'Refresh the Google Calendar busy times and write missing booking events';

    public function handle(GoogleSync $busy, GoogleAlert $alert, GoogleEventSync $events): int
    {
        $connection = GoogleConnection::current();
        if ($connection === null) {
            return self::SUCCESS;
        }

        $ok = true;

        try {
            if ($connection->read_busy && $connection->status === GoogleConnection::STATUS_CONNECTED) {
                $ok = $busy->refresh($connection);
            }
        } catch (Throwable $e) {
            report($e);
            $ok = false;
        }

        try {
            $alert->check();
        } catch (Throwable $e) {
            report($e);
        }

        $queued = 0;
        if ($connection->refresh()->write_events && $connection->status === GoogleConnection::STATUS_CONNECTED) {
            $queued = $this->catchUp($events, $connection);
        }

        $this->line(__('statamic-booking::cp.google_summary', ['ok' => $ok ? 1 : 0, 'queued' => $queued]));

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function catchUp(GoogleEventSync $events, GoogleConnection $connection): int
    {
        $queued = 0;
        $seen = [];

        // Bookings that should be in Google and are not (or not as they are now).
        $query = Booking::query()->where('endpoint', 'like', 'native:%')->whereNotNull('event_type_id')
            ->whereIn('status', [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED, Booking::STATUS_REQUESTED])
            ->whereNull('cancelled_at')
            ->where('scheduled_at', '>=', UtcDateTime::format(CarbonImmutable::now()->subDay()));

        $mappings = GoogleEvent::query()->get()->keyBy('booking_external_id');

        foreach ($query->lazyById() as $booking) {
            $seen[$booking->external_id] = true;

            if ($events->isCurrent($booking, $mappings->get($booking->external_id), $connection)) {
                continue;
            }

            if ($queued >= self::CATCH_UP_LIMIT) {
                return $queued;
            }

            SyncGoogleEvent::dispatch($booking->external_id);
            $queued++;
        }

        // Events in Google whose booking no longer stands (cancelled while Google was out of reach).
        $rest = $mappings->keys()->reject(fn ($externalId) => isset($seen[$externalId]))->all();
        foreach (array_chunk($rest, 200) as $ids) {
            foreach (Booking::query()->whereIn('external_id', $ids)->get() as $booking) {
                if ($queued >= self::CATCH_UP_LIMIT) {
                    return $queued;
                }

                if (! $events->isCurrent($booking, $mappings->get($booking->external_id), $connection)) {
                    SyncGoogleEvent::dispatch($booking->external_id);
                    $queued++;
                }
            }
        }

        return $queued;
    }
}
