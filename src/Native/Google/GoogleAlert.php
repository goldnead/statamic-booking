<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\Host;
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

    /** Each host is told about its own accounts, at its own address, and once: one host's problem is not another's. */
    public function check(?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();

        foreach (Host::query()->orderBy('id')->get() as $host) {
            $key = self::KEY.'.'.$host->id;
            $problems = GoogleHealth::problems($now, $host);

            if ($problems === []) {
                Cache::forget($key);

                continue;
            }

            // The `ignore` policy keeps offering slots, so nothing is closed and nobody needs to hear of it.
            if (! FeedHealth::blocks() || Cache::has($key)) {
                continue;
            }

            Cache::lock($key.'-notify', 60)->get(function () use ($key, $problems, $now, $host): void {
                if (! Cache::has($key) && $this->notify($host, $problems, $now)) {
                    Cache::forever($key, $now->toIso8601String());
                }
            });
        }
    }

    /** @param  list<array{entry: GoogleCalendarEntry, reason: string}>  $problems */
    private function notify(Host $host, array $problems, CarbonImmutable $now): bool
    {
        $recipient = $host->notificationEmail();

        if ($recipient === null) {
            Log::error('statamic-booking: the host has no email address and native.host_email is empty, the host was not told that Google Calendar blocks online booking.', [
                'host_id' => $host->id,
            ]);

            return false;
        }

        $since = GoogleHealth::since($now, $host);
        $timezone = $host->scheduleRow()->timezone;

        try {
            return $this->mailer->queueForHost($recipient, new FeedBlockedMail(
                'Google Calendar'.(Host::query()->count() > 1 ? ' ('.$host->name.')' : ''),
                $since?->setTimezone($timezone)->format('Y-m-d H:i T'),
                in_array(GoogleHealth::REAUTH, array_column($problems, 'reason'), true)
                    ? __('statamic-booking::cp.google_reauth_hint')
                    : $this->withoutUrls($problems[0]['entry']->last_error),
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
