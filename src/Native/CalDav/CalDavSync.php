<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Goldnead\StatamicBooking\Models\EventType;
use Illuminate\Support\Facades\Log;
use Throwable;

class CalDavSync
{
    /** Length of the `url` column of the calendar table. */
    private const URL_LIMIT = 500;

    public function __construct(private readonly CalDavClient $client) {}

    /**
     * Read the calendar list of the account again. New calendars start unticked and are never the target:
     * a CalDAV server has no "primary" calendar, so the host chooses.
     */
    public function refreshCalendars(CalDavConnection $account): bool
    {
        if (! $account->isConnected()) {
            return false;
        }

        try {
            $listed = $this->client->listCalendars($account);
        } catch (CalDavException $e) {
            if ($account->exists) {
                $account->update(['last_error' => $e->getMessage()]);
            }

            return false;
        }

        // A successful but empty list is more likely a lost permission or a half answer than a wish
        // to delete every calendar, with the target and the ticks. Keep what is stored and say so.
        if ($listed === [] && CalDavCalendarEntry::query()->forAccount($account)->exists()) {
            if ($account->exists) {
                $account->update(['last_error' => __('statamic-booking::cp.caldav_empty_calendar_list')]);
            }

            return false;
        }

        $this->storeCalendars($account, $listed);

        return true;
    }

    /** @param  list<array{url: string, summary: string|null, writable: bool}>  $listed */
    public function storeCalendars(CalDavConnection $account, array $listed): void
    {
        $keep = [];
        foreach ($listed as $item) {
            // The column holds 500 characters; a longer server value would break the save on a strict database.
            if (mb_strlen($item['url']) > self::URL_LIMIT) {
                Log::warning('CalDAV calendar address too long, skipped.', ['account' => $account->id, 'length' => mb_strlen($item['url'])]);

                continue;
            }

            $details = ['summary' => $item['summary'] === null ? null : mb_substr($item['summary'], 0, 255), 'writable' => $item['writable']];
            $entry = CalDavCalendarEntry::query()->firstOrCreate(['caldav_id' => $account->id, 'url' => $item['url']], $details);
            $entry->update($details);
            $keep[] = $entry->id;
        }

        $gone = CalDavCalendarEntry::query()->forAccount($account)->whereNotIn('id', $keep);
        // The write target never vanishes silently: it stays and says so (list and write error in the CP).
        $target = (clone $gone)->where('is_target', true)->first();
        (clone $gone)->where('is_target', false)->delete();

        if ($target !== null) {
            $target->update(['last_error' => __('statamic-booking::cp.caldav_target_gone')]);
            $account->update(['last_error' => null, 'write_error' => __('statamic-booking::cp.caldav_target_gone'), 'write_failed_at' => CarbonImmutable::now()]);

            return;
        }

        $account->update(['last_error' => null]);
    }

    /** A failed or incomplete answer never replaces the last complete copy. */
    public function refresh(CalDavConnection $account): bool
    {
        if (! $account->isConnected()) {
            return false;
        }

        $entries = CalDavCalendarEntry::query()->forAccount($account)->where('read_busy', true)->get();
        if ($entries->isEmpty()) {
            return true;
        }

        $now = CarbonImmutable::now();
        $from = $now->utc()->subDay()->startOfDay();
        $horizon = max(1, (int) config('statamic-booking.native.caldav.horizon_days', 90));
        $longest = (int) EventType::query()->where('active', true)->max('max_days_ahead');
        $to = $from->addDays(max($horizon, $longest + 2))->addDay();
        $own = array_fill_keys(CalDavEvent::query()->pluck('uid')->all(), true);
        $ok = true;

        foreach ($entries as $entry) {
            $entry->update(['attempted_at' => $now]);
            try {
                $ctag = $this->client->ctag($account, $entry->url);

                // Same collection tag and same window: nothing changed, the copy is as fresh as a new read.
                if ($ctag !== null && $ctag === $entry->ctag && $entry->busy !== null && $entry->window_to?->equalTo($to) === true) {
                    $entry->update(['fetched_at' => CarbonImmutable::now(), 'last_error' => null]);

                    continue;
                }

                $busy = $this->client->busy($account, $entry->url, $from, $to, $own);
                $entry->update(['busy' => $busy, 'ctag' => $ctag, 'window_to' => $to, 'fetched_at' => CarbonImmutable::now(), 'last_error' => null]);
            } catch (CalDavReauthRequired $e) {
                $entry->update(['last_error' => $e->getMessage()]);

                return false;
            } catch (Throwable $e) {
                if (! $e instanceof CalDavException) {
                    report($e);
                }
                $entry->update(['last_error' => $e instanceof CalDavException ? $e->getMessage() : __('statamic-booking::cp.caldav_read_error')]);
                $ok = false;
            }
        }

        return $ok;
    }

    public function refreshStale(int $maxAgeSeconds = 60): void
    {
        $now = CarbonImmutable::now();
        $cutoff = $now->subSeconds(30);
        $due = CalDavCalendarEntry::reading()->filter(fn (CalDavCalendarEntry $entry) => $entry->account->isConnected()
            && ($entry->fetched_at === null || $entry->fetched_at < $now->subSeconds($maxAgeSeconds))
            && ($entry->attempted_at === null || $entry->attempted_at <= $cutoff))->groupBy('caldav_id');

        foreach ($due as $entries) {
            $account = $entries->first()?->account;
            // Atomic claim: guests booking in parallel do not all refresh the same account.
            $claimed = CalDavCalendarEntry::query()->whereKey($entries->modelKeys())
                ->where(fn ($query) => $query->whereNull('attempted_at')->orWhere('attempted_at', '<=', UtcDateTime::format($cutoff)))
                ->toBase()->update(['attempted_at' => UtcDateTime::format($now)]);

            if ($claimed > 0 && $account !== null) {
                $this->refresh($account);
            }
        }
    }
}
