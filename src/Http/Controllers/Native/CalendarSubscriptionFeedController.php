<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Native;

use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\IcsFeed;
use Illuminate\Http\Response;

final class CalendarSubscriptionFeedController
{
    public function __invoke(IcsFeed $feed, string $token = ''): Response
    {
        $stored = Schedule::current()->feedTokenOrNull();
        $matches = hash_equals($stored ?? str_repeat('0', 40), str_pad($token, 40, '0'));

        if (! $matches || $stored === null || $token === '') {
            return response('', 404);
        }

        return response($feed->render(), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            // Let the subscriber cache briefly while keeping this secret feed out of shared caches.
            'Cache-Control' => 'private, max-age=300',
            'X-Robots-Tag' => 'noindex',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
