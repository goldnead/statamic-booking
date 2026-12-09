<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Carbon\CarbonImmutable;
use Closure;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Contracts\CalendarWriter;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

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
     * @param  (Closure(Builder<Booking>): mixed)|null  $scope  Narrows the bookings looked at (a freshly connected account only gets what is booked after it).
     * @return int How many jobs were queued.
     */
    public static function run(string $provider, Host $host, Collection $mappings, Closure $isCurrent, Closure $dispatch, int $limit, ?Closure $scope = null): int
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

        if ($scope !== null) {
            $scope($query);
        }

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
            // The scope holds back what was booked before the account was connected, whichever provider has the event now.
            if (! isset($dispatched[$key]) && ($scope === null || self::inScope(CalendarSubject::resolve($key), $scope))) {
                $dispatch($key);
                $dispatched[$key] = true;
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Whether the scope lets the event of a key through: a booking (or a participant of a collective one) passes when the
     * scope accepts its row, a group session when it accepts one of the guests that still stand (a guest who cancelled
     * does not put the session into the calendar). A key with nothing behind it passes nothing: there is no booking to write.
     *
     * @param  Closure(Builder<Booking>): mixed  $scope
     */
    private static function inScope(CalendarSubject $subject, Closure $scope): bool
    {
        $ids = $subject->booking !== null ? [$subject->booking->id] : ($subject->session?->bookings()
            ->whereIn('status', [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED, Booking::STATUS_REQUESTED])->whereNull('cancelled_at')
            ->pluck('id')->all() ?? []);
        if ($ids === []) {
            return false;
        }

        $query = Booking::query()->whereKey($ids);
        $scope($query);

        return $query->exists();
    }

    /**
     * The scope of the catch-up of an account that has just been connected: only what was booked after it. The bookings
     * from before wait until the host asks for them ({@see self::waiting()}, the "write now" button).
     *
     * @return (Closure(Builder<Booking>): mixed)|null
     */
    public static function since(?CarbonImmutable $since): ?Closure
    {
        return $since === null ? null : fn (Builder $query) => $query->where('created_at', '>=', self::inAppTimezone($since));
    }

    /**
     * Whether the safety belt of a freshly connected account keeps an event out of the calendar: `$since` is set, the
     * booking behind the subject was made before it, and the provider holds no event for it yet (an event that is there
     * keeps following the booking, whatever its age).
     */
    public static function holdsBack(CalendarSubject $subject, CarbonImmutable $since, bool $hasEvent): bool
    {
        return ! $hasEvent && ! self::inScope($subject, fn (Builder $query) => $query->where('created_at', '>=', self::inAppTimezone($since)));
    }

    /**
     * Whether the account table has the marker column yet. A site that has updated the code and not yet run `php artisan
     * migrate` must still be able to connect an account and use the "write now" button, without the safety belt.
     */
    public static function supported(Model $account): bool
    {
        return Schema::hasColumn($account->getTable(), 'catch_up_since');
    }

    /** `created_at` is written by Eloquent in the application's time zone (the addon's own times are UTC), so the marker is compared in that one. */
    private static function inAppTimezone(CarbonImmutable $moment): string
    {
        return $moment->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }

    /**
     * How many events the catch-up holds back for freshly connected accounts: the ones booked before the account
     * was connected and not in its calendar yet.
     *
     * @param  iterable<GoogleCalendarEntry|MicrosoftCalendarEntry|CalDavCalendarEntry>  $targets  The target calendar entries (one per host).
     */
    public static function waiting(CalendarWriter $writer, iterable $targets): int
    {
        $count = 0;
        /** @var Collection<string, Model> $noMappings Nothing is mapped here: what counts is whether the writer knows the key. */
        $noMappings = collect();
        $mapped = null;
        foreach ($targets as $target) {
            $since = $target->account->catch_up_since;
            if ($since === null) {
                continue;
            }

            // One read of the writer's mapped keys, not one query for each subject.
            $mapped ??= array_flip(array_map('strval', iterator_to_array($writer->mappedBookings(), false)));

            self::run(
                $writer->key(), CalendarSubject::hostOfAccount($target->account), $noMappings,
                fn (CalendarSubject $subject) => isset($mapped[$subject->key]),
                function () use (&$count): void {
                    $count++;
                },
                PHP_INT_MAX,
                fn (Builder $query) => $query->where('created_at', '<', self::inAppTimezone($since)),
            );
        }

        return $count;
    }
}
