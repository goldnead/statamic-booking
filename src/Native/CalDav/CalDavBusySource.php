<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\HostBlockingBusySource;
use Goldnead\StatamicBooking\Contracts\RefreshesBusySource;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The ticked calendars of the host's CalDAV accounts as one more source of busy times, next to the calendar
 * feeds. It reads the copy `CalDavSync` keeps in the database (a slot query must not wait for the server)
 * and applies the same health rule as the feeds.
 */
class CalDavBusySource implements HostBlockingBusySource, RefreshesBusySource
{
    public function busy(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->collect($from, $to, null);
    }

    public function busyForHost(Host $host, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->collect($from, $to, $host);
    }

    /** @return list<array{CarbonImmutable, CarbonImmutable}> */
    private function collect(CarbonImmutable $from, CarbonImmutable $to, ?Host $host): array
    {
        if ($from >= $to) {
            return [];
        }

        try {
            $entries = CalDavCalendarEntry::reading($host);
        } catch (Throwable $e) {
            // Database trouble: no CalDAV data, not a broken booking page.
            report($e);

            return [];
        }

        $busy = [];

        foreach ($entries as $entry) {
            if (($reason = CalDavHealth::reason($entry)) !== null) {
                // Every slot query passes here: log once per hour, not on each request.
                if (Cache::add('statamic-booking:caldav-unhealthy-logged', true, 3600)) {
                    Log::error('Booking CalDAV calendar is unhealthy.', [
                        'calendar' => $entry->id,
                        'reason' => $reason,
                        'last_error' => $entry->last_error ?? $entry->account->last_error,
                        'policy' => FeedHealth::blocks() ? 'block' : 'ignore',
                    ]);
                }

                // Without trustworthy data the owner may be busy anywhere in the range.
                if (FeedHealth::blocks()) {
                    return [[$from->utc(), $to->utc()]];
                }
            }

            foreach ($entry->busy ?? [] as [$start, $end]) {
                $startsAt = CarbonImmutable::parse($start);
                $endsAt = CarbonImmutable::parse($end);

                if ($startsAt < $to && $endsAt > $from) {
                    $busy[] = [$startsAt->utc(), $endsAt->utc()];
                }
            }
        }

        return $busy;
    }

    public function refreshStale(int $maxAgeSeconds): void
    {
        app(CalDavSync::class)->refreshStale($maxAgeSeconds);
    }

    public function blocking(?CarbonImmutable $now = null): bool
    {
        return CalDavHealth::blocking($now);
    }

    public function blockingForHost(Host $host, ?CarbonImmutable $now = null): bool
    {
        return CalDavHealth::blocking($now, $host);
    }
}
