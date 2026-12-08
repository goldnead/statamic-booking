<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\BusySource;
use Goldnead\StatamicBooking\Models\Feed;

class FeedBusySource implements BusySource
{
    public function busy(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($from >= $to) {
            return [];
        }

        $busy = [];

        foreach (Feed::query()->where('active', true)->whereNotNull('busy')->cursor() as $feed) {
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
