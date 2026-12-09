<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Goldnead\StatamicBooking\Native\Mail\FeedBlockedMail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the host once when an unhealthy CalDAV connection closes online booking
 * (the same rule and the same mail as for a calendar feed, see FeedAlert).
 *
 * "Already told" is a cache key, so no further column is needed: flushing the cache
 * mails the host once more while the connection is still unhealthy.
 */
class CalDavAlert
{
    private const KEY = 'statamic-booking.caldav-blocked';

    public function __construct(private readonly BookingMailer $mailer) {}

    public function check(?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $problems = CalDavHealth::problems($now);

        if ($problems === []) {
            Cache::forget(self::KEY);

            return;
        }

        // The `ignore` policy keeps offering slots, so nothing is closed and nobody needs to hear of it.
        if (! FeedHealth::blocks() || Cache::has(self::KEY)) {
            return;
        }

        Cache::lock(self::KEY.'-notify', 60)->get(function () use ($problems, $now): void {
            if (! Cache::has(self::KEY) && $this->notify($problems, $now)) {
                Cache::forever(self::KEY, $now->toIso8601String());
            }
        });
    }

    /** @param  list<array{entry: CalDavCalendarEntry, reason: string}>  $problems */
    private function notify(array $problems, CarbonImmutable $now): bool
    {
        $recipient = trim((string) config('statamic-booking.native.host_email'));

        if ($recipient === '') {
            Log::error('statamic-booking: native.host_email is empty, the host was not told that the CalDAV calendar blocks online booking.');

            return false;
        }

        $since = CalDavHealth::since($now);
        $timezone = Schedule::current()->timezone;

        try {
            return $this->mailer->queueForHost($recipient, new FeedBlockedMail(
                'Apple / iCloud (CalDAV)',
                $since?->setTimezone($timezone)->format('Y-m-d H:i T'),
                in_array(CalDavHealth::REAUTH, array_column($problems, 'reason'), true)
                    ? __('statamic-booking::cp.caldav_reauth_hint')
                    : $problems[0]['entry']->last_error,
                cp_route('booking.caldav.index'),
            ));
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
