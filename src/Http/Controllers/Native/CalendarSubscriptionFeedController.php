<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Native;

use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\IcsFeed;
use Illuminate\Http\Response;

final class CalendarSubscriptionFeedController
{
    public function __invoke(IcsFeed $feed, string $token = ''): Response
    {
        $schedule = $token === '' ? null : $this->scheduleFor($token);

        // A schedule without a host would list every host's appointments: that is no subscription address.
        if ($schedule === null || $schedule->host === null) {
            return response('', 404);
        }

        return response($feed->render($schedule->host), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            // Let the subscriber cache briefly while keeping this secret feed out of shared caches.
            'Cache-Control' => 'private, max-age=300',
            'X-Robots-Tag' => 'noindex',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** Each host has a subscription address of its own: the token tells whose schedule it opens. */
    private function scheduleFor(string $token): ?Schedule
    {
        $found = null;

        // Every stored token is compared, so how long the answer takes does not say which host (if any) matched.
        foreach (Schedule::query()->whereNotNull('feed_token')->with('host')->get() as $schedule) {
            $stored = $schedule->feedTokenOrNull();
            if ($stored !== null && hash_equals($stored, str_pad($token, 40, '0')) && $found === null) {
                $found = $schedule;
            }
        }

        return $found;
    }
}
