<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Keeps the local copy of the ticked calendars' busy times current (the read side of the Google connection). */
class GoogleSync
{
    /** One freebusy call covers at most this many days: the documented range limit is not known (see GoogleClient). */
    private const CHUNK_DAYS = 31;

    /** freeBusy.query documents at most 50 calendars per call. */
    private const CALENDARS_PER_CALL = 50;

    public function __construct(private readonly GoogleClient $client) {}

    /**
     * Read the busy times of the ticked calendars of one account. A calendar Google reports an
     * error for keeps its old copy and shows the error; the others are updated.
     *
     * @return bool Whether every ticked calendar of the account was read.
     */
    public function refresh(GoogleConnection $account): bool
    {
        $entries = GoogleCalendarEntry::query()->forAccount($account)->where('read_busy', true)->get();

        if ($entries->isEmpty() || ! $account->isConnected()) {
            return false;
        }

        $now = CarbonImmutable::now();
        GoogleCalendarEntry::query()->whereKey($entries->modelKeys())->toBase()->update(['attempted_at' => UtcDateTime::format($now)]);

        $ok = true;

        foreach ($entries->chunk(self::CALENDARS_PER_CALL) as $group) {
            try {
                $busy = $this->fetch($account, $group->pluck('calendar_id')->all());
            } catch (Throwable $e) {
                $ok = false;
                $message = $e instanceof GoogleException ? $e->getMessage() : 'Unexpected error while reading Google Calendar.';
                if (! $e instanceof GoogleException) {
                    report($e);
                }

                // The cached data stays valid until `max_age_minutes`, see GoogleHealth.
                foreach ($group as $entry) {
                    $entry->forceFill(['last_error' => mb_substr($message, 0, 500)])->save();
                }

                continue;
            }

            foreach ($group as $entry) {
                $result = $busy[$entry->calendar_id];

                if ($result['error'] !== null) {
                    $ok = false;
                    $entry->forceFill(['last_error' => mb_substr($result['error'], 0, 500)])->save();

                    continue;
                }

                $entry->forceFill(['busy' => $result['busy'], 'fetched_at' => CarbonImmutable::now(), 'last_error' => null])->save();
            }
        }

        return $ok;
    }

    /**
     * Fetch the account's calendar list and bring the stored one in line: new calendars appear
     * (unticked, except that the first-ever list ticks the primary one and makes it the target),
     * vanished ones go. Ticks and the target are the host's and stay.
     *
     * @return bool Whether the list could be read.
     */
    public function refreshCalendars(GoogleConnection $account): bool
    {
        if (! $account->grants(GoogleClient::SCOPE_CALENDAR_LIST)) {
            $account->forceFill(['last_error' => 'Google did not grant the permission to list calendars. Connect the account again.'])->save();

            return false;
        }

        try {
            $listed = $this->client->listCalendars($account);
        } catch (GoogleException $e) {
            $account->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return false;
        }

        // A successful but empty list is more likely a lost permission or a half answer than a wish
        // to delete every calendar, with the target and the ticks. Keep what is stored and say so.
        if ($listed === [] && GoogleCalendarEntry::query()->forAccount($account)->exists()) {
            $account->forceFill(['last_error' => 'Google returned no calendars. The stored calendars were kept; check the account and connect it again if needed.'])->save();

            return false;
        }

        $first = ! GoogleCalendarEntry::query()->forAccount($account)->exists();
        $defaultTarget = null;
        $keep = [];

        foreach ($listed as $item) {
            $entry = GoogleCalendarEntry::query()->firstOrNew(['google_id' => $account->id, 'calendar_id' => $item['id']]);
            $isNew = ! $entry->exists;
            $entry->fill(['summary' => $item['summary'], 'is_primary' => $item['primary'], 'writable' => $item['writable']]);

            // A fresh account starts with its primary calendar ticked: that is what most hosts want, and one click less.
            if ($isNew && $first && $item['primary'] && $account->grants(GoogleClient::SCOPE_FREEBUSY)) {
                $entry->read_busy = true;
            }

            $entry->save();
            if ($isNew && $first && $item['primary'] && $item['writable'] && $account->grants(GoogleClient::SCOPE_EVENTS)) {
                $defaultTarget ??= $entry->id;
            }
            $keep[] = $entry->id;
        }

        GoogleCalendarEntry::query()->forAccount($account)->whereNotIn('id', $keep)->delete();

        if ($defaultTarget !== null) {
            TargetCalendar::set('google', $defaultTarget, onlyIfEmpty: true);
        }

        $email = collect($listed)->firstWhere('primary', true)['id'] ?? null;
        $account->forceFill(['email' => $email ?? $account->email, 'last_error' => null])->save();

        return true;
    }

    /**
     * Before a booking is made: each copy may be at most `$maxAgeSeconds` old. A failed attempt
     * is not repeated within 30 seconds (the guest is waiting, and Google may be down).
     */
    public function refreshStale(int $maxAgeSeconds = 60): void
    {
        $now = CarbonImmutable::now();
        $due = [];

        foreach (GoogleCalendarEntry::reading() as $entry) {
            if (! $entry->account->isConnected()) {
                continue;
            }

            if ($entry->fetched_at !== null && $entry->fetched_at >= $now->subSeconds($maxAgeSeconds)) {
                continue;
            }

            if ($entry->attempted_at !== null && $entry->attempted_at > $now->subSeconds(30)) {
                continue;
            }

            $due[$entry->google_id][] = $entry->id;
        }

        foreach ($due as $accountId => $ids) {
            // Claimed before the call, as the feeds do, so parallel bookings do not all ask Google.
            $claimed = GoogleCalendarEntry::query()->whereKey($ids)
                ->where(fn ($query) => $query->whereNull('attempted_at')->orWhere('attempted_at', '<=', UtcDateTime::format($now->subSeconds(30))))
                ->toBase()->update(['attempted_at' => UtcDateTime::format($now)]);

            if ($claimed > 0 && ($account = GoogleConnection::query()->find($accountId)) !== null) {
                $this->refresh($account);
            }
        }
    }

    /**
     * @param  list<string>  $calendarIds
     * @return array<string, array{busy: list<array{string, string}>, error: string|null}>
     */
    private function fetch(GoogleConnection $account, array $calendarIds): array
    {
        $from = CarbonImmutable::now()->utc()->subDay()->startOfDay();
        $end = $from->addDays($this->horizonDays())->addDay();
        $result = array_fill_keys($calendarIds, ['busy' => [], 'error' => null]);

        for ($start = $from; $start < $end; $start = $start->addDays(self::CHUNK_DAYS)) {
            $until = $start->addDays(self::CHUNK_DAYS)->min($end);

            foreach ($this->client->freeBusy($account, $start, $until, $calendarIds) as $id => $answer) {
                if ($answer['error'] !== null) {
                    $result[$id]['error'] = $answer['error'];

                    continue;
                }

                foreach ($answer['busy'] as [$busyFrom, $busyTo]) {
                    $result[$id]['busy'][] = [$busyFrom->toIso8601ZuluString(), $busyTo->toIso8601ZuluString()];
                }
            }
        }

        // A period that crosses a chunk border arrives twice, cut in two: harmless for the slot maths.
        return $result;
    }

    /** At least as far ahead as any active appointment type can be booked. */
    private function horizonDays(): int
    {
        $configured = max(1, (int) config('statamic-booking.native.google.horizon_days', 90));

        try {
            $longest = (int) EventType::query()->where('active', true)->max('max_days_ahead');
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not read the longest booking horizon.', ['exception' => $e->getMessage()]);
            $longest = 0;
        }

        return max($configured, $longest + 2);
    }
}
