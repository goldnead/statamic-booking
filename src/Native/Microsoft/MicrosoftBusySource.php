<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\HostBlockingBusySource;
use Goldnead\StatamicBooking\Contracts\RefreshesBusySource;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The ticked calendars of the host's Microsoft accounts as one more source of busy times, next to
 * the calendar feeds. It reads the copy `MicrosoftSync` keeps in the database (a slot query must not
 * wait for Microsoft) and applies the same health rule as the feeds.
 */
class MicrosoftBusySource implements HostBlockingBusySource, RefreshesBusySource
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
            $entries = MicrosoftCalendarEntry::reading($host);
        } catch (Throwable $e) {
            // Database trouble: no Microsoft data, not a broken booking page.
            report($e);

            return [];
        }

        $busy = [];

        foreach ($entries as $entry) {
            if (($reason = MicrosoftHealth::reason($entry)) !== null) {
                // Every slot query passes here: log once per hour, not on each request.
                if (Cache::add('statamic-booking:microsoft-unhealthy-logged', true, 3600)) {
                    Log::error('Booking Microsoft calendar is unhealthy.', [
                        'calendar' => $entry->calendar_id,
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
        app(MicrosoftSync::class)->refreshStale($maxAgeSeconds);
    }

    public function blocking(?CarbonImmutable $now = null): bool
    {
        return MicrosoftHealth::blocking($now);
    }

    public function blockingForHost(Host $host, ?CarbonImmutable $now = null): bool
    {
        return MicrosoftHealth::blocking($now, $host);
    }
}
