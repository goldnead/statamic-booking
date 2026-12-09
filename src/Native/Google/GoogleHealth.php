<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;

/**
 * Same rule as {@see FeedHealth} for a calendar feed, applied to the Google
 * connection: when its busy times cannot be trusted, the owner may be busy
 * anywhere, and `native.feeds.when_unhealthy` decides what that does to the slots
 * (`block` closes them, `ignore` keeps the last cached data).
 *
 * Unhealthy is: the connection reads busy times and either never loaded them, has
 * not loaded them for `native.feeds.max_age_minutes`, or needs a new consent. A
 * connection that only writes events has nothing to be unhealthy about.
 */
class GoogleHealth
{
    public const NEVER_FETCHED = 'never_fetched';

    public const STALE = 'stale';

    public const REAUTH = 'reauth_required';

    /** @return 'never_fetched'|'stale'|'reauth_required'|null */
    public static function reason(?GoogleConnection $connection, ?CarbonImmutable $now = null): ?string
    {
        if ($connection === null || ! $connection->read_busy) {
            return null;
        }

        if ($connection->status === GoogleConnection::STATUS_REAUTH) {
            return self::REAUTH;
        }

        if ($connection->fetched_at === null) {
            return self::NEVER_FETCHED;
        }

        $minutes = max(0, (int) config('statamic-booking.native.feeds.max_age_minutes', 360));

        return ($now ?? CarbonImmutable::now()) >= $connection->fetched_at->addMinutes($minutes) ? self::STALE : null;
    }

    /** The moment the connection became unhealthy, or null while it is healthy. */
    public static function since(?GoogleConnection $connection, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        return match (self::reason($connection, $now)) {
            self::NEVER_FETCHED => $connection?->connected_at,
            self::STALE => $connection?->fetched_at?->addMinutes(max(0, (int) config('statamic-booking.native.feeds.max_age_minutes', 360))),
            self::REAUTH => $connection?->getAttribute('updated_at') === null ? null : CarbonImmutable::instance($connection->getAttribute('updated_at')),
            default => null,
        };
    }

    /** Whether an unhealthy connection currently keeps every slot closed. */
    public static function blocking(?CarbonImmutable $now = null): bool
    {
        return FeedHealth::blocks() && self::reason(GoogleConnection::current(), $now) !== null;
    }
}
