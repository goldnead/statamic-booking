<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\Mail\FeedBlockedMail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the host once when an unhealthy calendar feed closes online booking.
 *
 * ponytail: "already told" lives in the cache (`Cache::forever`, one key per feed id) so the
 * addon needs no migration. The limit: flushing the cache, or a cache store that does not
 * persist, mails the host again while the feed is still unhealthy. A key for a feed that was
 * deleted while unhealthy stays behind; it is a few bytes and ids are not reused.
 */
class FeedAlert
{
    public function __construct(private readonly BookingMailer $mailer) {}

    public function check(?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();

        foreach (Feed::query()->where('active', true)->lazyById() as $feed) {
            $key = self::key($feed->id);

            if (FeedHealth::reason($feed, $now) === null) {
                Cache::forget($key);

                continue;
            }

            // The `ignore` policy keeps offering slots, so nothing is closed and nobody needs to hear of it.
            if (! FeedHealth::blocks() || Cache::has($key)) {
                continue;
            }

            if ($this->notify($feed, $now)) {
                Cache::forever($key, $now->toIso8601String());
            }
        }

        // An inactive feed no longer blocks anything, so its episode is over.
        foreach (Feed::query()->where('active', false)->pluck('id') as $id) {
            Cache::forget(self::key($id));
        }
    }

    private function notify(Feed $feed, CarbonImmutable $now): bool
    {
        // The host the feed belongs to is told, at its own address (the default host's is `native.host_email`).
        $host = $feed->host ?? Host::default();
        $recipient = $host->notificationEmail();

        if ($recipient === null) {
            // Never marked as told: once the address is set, the next run sends the mail.
            Log::error('statamic-booking: the host has no email address and native.host_email is empty, the host was not told that a calendar blocks online booking.', [
                'feed_id' => $feed->id,
                'host_id' => $host->id,
            ]);

            return false;
        }

        $since = FeedHealth::since($feed, $now);
        $timezone = $host->scheduleRow()->timezone;

        try {
            return $this->mailer->queueForHost($recipient, new FeedBlockedMail(
                self::redact($feed->label, $feed),
                $feed->fetched_at === null ? null : $since?->setTimezone($timezone)->format('Y-m-d H:i T'),
                $feed->last_error === null ? null : self::redact($feed->last_error, $feed),
                cp_route('booking.calendars.index'),
            ));
        } catch (Throwable $e) {
            // One broken mail must not keep the refresh command from finishing.
            report($e);

            return false;
        }
    }

    /** No calendar address ever goes into a mail: neither the stored one nor anything that looks like a URL. */
    private static function redact(string $text, Feed $feed): string
    {
        $address = (string) $feed->url;
        $text = $address === '' ? $text : str_replace($address, '[redacted]', $text);

        return mb_substr((string) preg_replace('~(?:https?|webcal)://\S+~i', '[redacted]', $text), 0, 200);
    }

    private static function key(int|string $id): string
    {
        return 'statamic-booking.feed-blocked.'.$id;
    }
}
