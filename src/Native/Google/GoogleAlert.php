<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Goldnead\StatamicBooking\Native\Mail\FeedBlockedMail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the host once when an unhealthy Google connection closes online booking
 * (the same rule and the same mail as for a calendar feed, see FeedAlert).
 *
 * "Already told" is a cache key, so no further column is needed: flushing the cache
 * mails the host once more while the connection is still unhealthy.
 */
class GoogleAlert
{
    private const KEY = 'statamic-booking.google-blocked';

    public function __construct(private readonly BookingMailer $mailer) {}

    public function check(?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $connection = GoogleConnection::current();

        if (GoogleHealth::reason($connection, $now) === null) {
            Cache::forget(self::KEY);

            return;
        }

        // The `ignore` policy keeps offering slots, so nothing is closed and nobody needs to hear of it.
        if (! FeedHealth::blocks() || Cache::has(self::KEY)) {
            return;
        }

        if ($this->notify($connection, $now)) {
            Cache::forever(self::KEY, $now->toIso8601String());
        }
    }

    private function notify(?GoogleConnection $connection, CarbonImmutable $now): bool
    {
        $recipient = trim((string) config('statamic-booking.native.host_email'));

        if ($recipient === '') {
            Log::error('statamic-booking: native.host_email is empty, the host was not told that Google Calendar blocks online booking.');

            return false;
        }

        $since = GoogleHealth::since($connection, $now);
        $timezone = Schedule::current()->timezone;

        try {
            return $this->mailer->queueForHost($recipient, new FeedBlockedMail(
                'Google Calendar',
                $since?->setTimezone($timezone)->format('Y-m-d H:i T'),
                $connection?->status === GoogleConnection::STATUS_REAUTH
                    ? __('statamic-booking::cp.google_reauth_hint')
                    : $this->withoutUrls($connection?->last_error),
                cp_route('booking.google.index'),
            ));
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Google's messages sometimes carry a console link: no address goes into a mail. */
    private function withoutUrls(?string $text): ?string
    {
        return $text === null ? null : mb_substr((string) preg_replace('~(?:https?|webcal)://\S+~i', '[redacted]', $text), 0, 200);
    }
}
