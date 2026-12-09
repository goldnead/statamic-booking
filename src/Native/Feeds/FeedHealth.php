<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Native\Google\GoogleHealth;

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

    /** Whether an unhealthy active calendar (a feed or the Google connection) currently keeps every slot closed. */
    public static function anyBlocking(?CarbonImmutable $now = null): bool
    {
        if (! self::blocks()) {
            return false;
        }

        foreach (Feed::query()->where('active', true)->cursor() as $feed) {
            if (self::reason($feed, $now) !== null) {
                return true;
            }
        }

        return GoogleHealth::blocking($now);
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
