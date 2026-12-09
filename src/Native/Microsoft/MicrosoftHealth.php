<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;

/**
 * Same rule as {@see FeedHealth} for a calendar feed, applied to each Microsoft calendar that
 * is ticked for busy times: when its busy times cannot be trusted, the owner may be busy
 * anywhere, and `native.feeds.when_unhealthy` decides what that does to the slots
 * (`block` closes them, `ignore` keeps the last cached data).
 *
 * Unhealthy is: a ticked calendar that never loaded, has not loaded for
 * `native.feeds.max_age_minutes`, or sits on an account that needs a new consent. One bad
 * calendar is enough: it may be exactly the one that holds the appointment. Calendars that are
 * not ticked, and an account that only writes events, have nothing to be unhealthy about.
 */
class MicrosoftHealth
{
    public const NEVER_FETCHED = 'never_fetched';

    public const STALE = 'stale';

    public const REAUTH = 'reauth_required';

    /** @return 'never_fetched'|'stale'|'reauth_required'|null */
    public static function reason(MicrosoftCalendarEntry $entry, ?CarbonImmutable $now = null): ?string
    {
        if (! $entry->read_busy) {
            return null;
        }

        if ($entry->account->status === MicrosoftConnection::STATUS_REAUTH) {
            return self::REAUTH;
        }

        if ($entry->fetched_at === null) {
            return self::NEVER_FETCHED;
        }

        return ($now ?? CarbonImmutable::now()) >= $entry->fetched_at->addMinutes(self::maxAgeMinutes()) ? self::STALE : null;
    }

    /**
     * @param  Host|null  $host  Only the calendars of this host's accounts (null: every host's).
     * @return list<array{entry: MicrosoftCalendarEntry, reason: string}>
     */
    public static function problems(?CarbonImmutable $now = null, ?Host $host = null): array
    {
        $problems = [];

        foreach (MicrosoftCalendarEntry::reading($host) as $entry) {
            if (($reason = self::reason($entry, $now)) !== null) {
                $problems[] = ['entry' => $entry, 'reason' => $reason];
            }
        }

        return $problems;
    }

    /** The moment the first of the unhealthy calendars became unhealthy, or null while all are healthy. */
    public static function since(?CarbonImmutable $now = null, ?Host $host = null): ?CarbonImmutable
    {
        $moments = [];

        foreach (self::problems($now, $host) as ['entry' => $entry, 'reason' => $reason]) {
            $moment = match ($reason) {
                self::NEVER_FETCHED => $entry->account->connected_at ?? $entry->updated_at,
                self::STALE => $entry->fetched_at?->addMinutes(self::maxAgeMinutes()),
                default => $entry->account->updated_at,
            };

            if ($moment !== null) {
                $moments[] = CarbonImmutable::instance($moment);
            }
        }

        return $moments === [] ? null : min($moments);
    }

    /** Whether an unhealthy calendar currently keeps every slot closed. */
    public static function blocking(?CarbonImmutable $now = null, ?Host $host = null): bool
    {
        return FeedHealth::blocks() && self::problems($now, $host) !== [];
    }

    private static function maxAgeMinutes(): int
    {
        return max(0, (int) config('statamic-booking.native.feeds.max_age_minutes', 360));
    }
}
