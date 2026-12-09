<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Carbon\CarbonImmutable;
use Closure;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\Host;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The part of the scheduled run every provider shares: find the events of one host that are missing or wrong and queue
 * a job for each, up to a limit. An event is a booking, a group session or one participant of a collective booking.
 */
final class CalendarCatchUp
{
    /**
     * @template TMapping of Model
     *
     * @param  string  $provider  The writer's key.
     * @param  Collection<array-key, TMapping>  $mappings  The provider's mappings, by key.
     * @param  Closure(CalendarSubject, TMapping|null): bool  $isCurrent  Whether the provider already shows the subject as it should.
     * @param  Closure(string): mixed  $dispatch  Queues the sync job of a key.
     * @return int How many jobs were queued.
     */
    public static function run(string $provider, Host $host, Collection $mappings, Closure $isCurrent, Closure $dispatch, int $limit): int
    {
        $queued = 0;
        $seen = [];
        $dispatched = [];

        // Events that should be in the calendar and are not (or not as they are now).
        $query = Booking::query()->where('endpoint', 'like', 'native:%')->whereNotNull('event_type_id')
            ->whereIn('status', [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED, Booking::STATUS_REQUESTED])
            ->whereNull('cancelled_at')
            // What `CalendarSubject` reads of every booking (its host and type, the other hosts of a collective booking, the
            // session of a group guest with its host, type and guests). Loaded together, not one query each.
            ->with(['host', 'hosts', 'eventType', 'session.host', 'session.eventType', 'session.bookings.eventType'])
            ->where('scheduled_at', '>=', UtcDateTime::format(CarbonImmutable::now()->subDay()));

        foreach ($query->lazyById() as $booking) {
            foreach (CalendarSubject::subjectsFor($booking) as $subject) {
                if ($subject->host->id !== $host->id || isset($seen[$subject->key])) {
                    continue;
                }

                $seen[$subject->key] = true;

                if ($isCurrent($subject, $mappings->get($subject->key))) {
                    continue;
                }

                if ($queued >= $limit) {
                    return $queued;
                }

                $dispatch($subject->key);
                $dispatched[$subject->key] = true;
                $queued++;
            }
        }

        // A mapping can outlive a cancellation, a failed write or even a removed booking.
        foreach ($mappings->keys()->reject(fn ($key) => isset($seen[$key]))->all() as $key) {
            $subject = CalendarSubject::resolve((string) $key);
            if ($subject->host->id !== $host->id || $isCurrent($subject, $mappings->get($key))) {
                continue;
            }

            if ($queued >= $limit) {
                return $queued;
            }

            $dispatch((string) $key);
            $dispatched[$key] = true;
            $queued++;
        }

        foreach (ExternalCalendars::previousBookings($provider, $host) as $key) {
            if ($queued >= $limit) {
                break;
            }
            if (! isset($dispatched[$key])) {
                $dispatch($key);
                $dispatched[$key] = true;
                $queued++;
            }
        }

        return $queued;
    }
}
