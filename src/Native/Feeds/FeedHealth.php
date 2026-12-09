<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Goldnead\StatamicBooking\Contracts\BlockingBusySource;
use Goldnead\StatamicBooking\Contracts\HostBlockingBusySource;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Host;

/**
 * An active calendar is unhealthy when it never loaded or its last successful
 * fetch is older than `native.feeds.max_age_minutes`. A failed refresh alone
 * does not make it unhealthy: the cached data stays valid for that long.
 */
class FeedHealth
{
    public const NEVER_FETCHED = 'never_fetched';

    public const STALE = 'stale';

    /** @return 'never_fetched'|'stale'|null */
    public static function reason(Feed $feed, ?CarbonImmutable $now = null): ?string
    {
        if (! $feed->active) {
            return null;
        }

        if ($feed->fetched_at === null) {
            return self::NEVER_FETCHED;
        }

        return ($now ?? CarbonImmutable::now()) >= self::expiresAt($feed->fetched_at) ? self::STALE : null;
    }

    /** The moment the feed became unhealthy, or null while it is healthy (or switched off). */
    public static function since(Feed $feed, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        return match (self::reason($feed, $now)) {
            self::NEVER_FETCHED => self::createdAt($feed),
            self::STALE => self::expiresAt($feed->fetched_at),
            default => null,
        };
    }

    public static function blocks(): bool
    {
        return config('statamic-booking.native.feeds.when_unhealthy', 'block') !== 'ignore';
    }

    /**
     * Whether an unhealthy active calendar (a feed or an account's calendar) currently keeps every slot closed.
     *
     * @param  Host|null  $host  Only the calendars of this host count (null: every host's). A source that does not say whose
     *                           calendar it reads counts for every host.
     */
    public static function anyBlocking(?CarbonImmutable $now = null, ?Host $host = null): bool
    {
        if (! self::blocks()) {
            return false;
        }

        $feeds = Feed::query()->where('active', true);
        if ($host !== null) {
            $feeds->forHost($host);
        }
        foreach ($feeds->cursor() as $feed) {
            if (self::reason($feed, $now) !== null) {
                return true;
            }
        }

        // The other sources (Google, Microsoft, CalDAV) judge themselves.
        foreach (app()->tagged('statamic-booking.busy-sources') as $source) {
            if (! $source instanceof BlockingBusySource) {
                continue;
            }

            $blocking = $host !== null && $source instanceof HostBlockingBusySource
                ? $source->blockingForHost($host, $now)
                : $source->blocking($now);
            if ($blocking) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the sources of the hosts that decide a type's slots close them: its host, or for a collective type every
     * required host (an optional one only falls out of a booking when it is busy). A calendar of another host does not count.
     */
    public static function blockingFor(EventType $type, ?CarbonImmutable $now = null): bool
    {
        $hosts = $type->isCollective()
            ? $type->hosts()->get()->filter(fn (Host $host) => $host->isRequired())
            : collect([$type->resolveHost()]);

        foreach ($hosts as $host) {
            if (self::anyBlocking($now, $host)) {
                return true;
            }
        }

        return false;
    }

    private static function createdAt(Feed $feed): ?CarbonImmutable
    {
        $createdAt = $feed->getAttribute('created_at');

        return $createdAt instanceof DateTimeInterface ? CarbonImmutable::instance($createdAt) : null;
    }

    private static function expiresAt(CarbonImmutable $fetchedAt): CarbonImmutable
    {
        $minutes = max(0, (int) config('statamic-booking.native.feeds.max_age_minutes', 360));

        return $fetchedAt->addMinutes($minutes);
    }
}
