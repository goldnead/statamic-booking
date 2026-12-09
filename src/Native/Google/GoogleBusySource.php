<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\BusySource;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The host's Google Calendar as one more source of busy times, next to the
 * calendar feeds. It reads the copy `GoogleSync` keeps in the database (a slot
 * query must not wait for Google) and applies the same health rule as the feeds.
 */
class GoogleBusySource implements BusySource
{
    public function busy(CarbonImmutable $from, CarbonImmutable $to): array
    {
        try {
            $connection = GoogleConnection::current();
        } catch (Throwable $e) {
            // Table missing (update before migrate) or database trouble: no Google data, not a broken booking page.
            report($e);

            return [];
        }

        if ($from >= $to || $connection === null || ! $connection->read_busy) {
            return [];
        }

        if (($reason = GoogleHealth::reason($connection)) !== null) {
            // Every slot query passes here: log once per hour, not on each request.
            if (Cache::add('statamic-booking:google-unhealthy-logged', true, 3600)) {
                Log::error('Booking Google calendar is unhealthy.', [
                    'reason' => $reason,
                    'last_error' => $connection->last_error,
                    'policy' => FeedHealth::blocks() ? 'block' : 'ignore',
                ]);
            }

            // Without trustworthy data the owner may be busy anywhere in the range.
            if (FeedHealth::blocks()) {
                return [[$from->utc(), $to->utc()]];
            }
        }

        $busy = [];
        foreach ($connection->busy ?? [] as [$start, $end]) {
            $startsAt = CarbonImmutable::parse($start);
            $endsAt = CarbonImmutable::parse($end);

            if ($startsAt < $to && $endsAt > $from) {
                $busy[] = [$startsAt->utc(), $endsAt->utc()];
            }
        }

        return $busy;
    }
}
