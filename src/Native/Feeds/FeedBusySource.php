<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\BusySource;
use Goldnead\StatamicBooking\Models\Feed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class FeedBusySource implements BusySource
{
    public function busy(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($from >= $to) {
            return [];
        }

        $busy = [];
        $now = CarbonImmutable::now();

        foreach (Feed::query()->where('active', true)->cursor() as $feed) {
            if (($reason = FeedHealth::reason($feed, $now)) !== null) {
                // Every slot query passes here: log once per feed and hour, not on each request.
                if (Cache::add('statamic-booking:feed-unhealthy-logged:'.$feed->id, true, 3600)) {
                    Log::error('Booking calendar feed is unhealthy.', [
                        'feed_id' => $feed->id,
                        'reason' => $reason,
                        'last_error' => $feed->last_error,
                        'policy' => FeedHealth::blocks() ? 'block' : 'ignore',
                    ]);
                }

                // Without trustworthy data the owner may be busy anywhere in the range.
                if (FeedHealth::blocks()) {
                    $busy[] = [$from->utc(), $to->utc()];

                    continue;
                }
            }

            foreach ($feed->busy ?? [] as [$start, $end]) {
                $startsAt = CarbonImmutable::parse($start);
                $endsAt = CarbonImmutable::parse($end);

                if ($startsAt < $to && $endsAt > $from) {
                    $busy[] = [$startsAt->utc(), $endsAt->utc()];
                }
            }
        }

        return $busy;
    }
}
