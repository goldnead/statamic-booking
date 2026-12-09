<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Throwable;

class MicrosoftSync
{
    public function __construct(private readonly MicrosoftClient $client) {}

    public function refreshCalendars(MicrosoftConnection $account): bool
    {
        if (! $account->isConnected()) {
            return false;
        }

        try {
            $listed = $this->client->listCalendars($account);
        } catch (MicrosoftException $e) {
            $account->update(['last_error' => $e->getMessage()]);

            return false;
        }

        // A successful but empty list is more likely a lost permission or a half answer than a wish
        // to delete every calendar, with the target and the ticks. Keep what is stored and say so.
        if ($listed === [] && MicrosoftCalendarEntry::query()->forAccount($account)->exists()) {
            $account->update(['last_error' => __('statamic-booking::cp.microsoft_empty_calendar_list')]);

            return false;
        }

        $first = ! MicrosoftCalendarEntry::query()->forAccount($account)->exists();
        $defaultTarget = null;
        $keep = [];

        foreach ($listed as $item) {
            $details = ['summary' => $item['summary'], 'is_primary' => $item['primary'], 'writable' => $item['writable']];
            $entry = MicrosoftCalendarEntry::query()->firstOrCreate(
                ['microsoft_id' => $account->id, 'calendar_id' => $item['id']],
                $details + ['read_busy' => $first && $item['primary'] && $account->canRead()],
            );
            $entry->update($details);
            $keep[] = $entry->id;

            if ($first && $entry->wasRecentlyCreated && $item['primary'] && $entry->writable && $account->canWrite()) {
                $defaultTarget ??= $entry->id;
            }
        }

        MicrosoftCalendarEntry::query()->forAccount($account)->whereNotIn('id', $keep)->delete();
        if ($defaultTarget !== null) {
            TargetCalendar::set('microsoft', $defaultTarget, onlyIfEmpty: true);
        }
        $account->update(['last_error' => null]);

        return true;
    }

    /** Eine unvollständige Antwort ersetzt die letzte vollständige Kopie nicht. */
    public function refresh(MicrosoftConnection $account): bool
    {
        if (! $account->isConnected()) {
            return false;
        }

        $entries = MicrosoftCalendarEntry::query()->forAccount($account)->where('read_busy', true)->get();
        if ($entries->isEmpty()) {
            return true;
        }

        $now = CarbonImmutable::now();
        $from = $now->utc()->subDay()->startOfDay();
        $horizon = max(1, (int) config('statamic-booking.native.microsoft.horizon_days', 90));
        $longest = (int) EventType::query()->where('active', true)->max('max_days_ahead');
        $to = $from->addDays(max($horizon, $longest + 2))->addDay();
        $own = MicrosoftEvent::query()->where('microsoft_id', $account->id)->get(['microsoft_event_id', 'transaction_id']);
        $ownEvents = array_fill_keys($own->pluck('microsoft_event_id')->filter()->all(), true);
        $ownTransactions = array_fill_keys($own->pluck('transaction_id')->all(), true);
        $ok = true;

        foreach ($entries as $entry) {
            $entry->update(['attempted_at' => $now]);
            try {
                $busy = $this->client->busy($account, $entry->calendar_id, $from, $to, $ownEvents, $ownTransactions);
                $entry->update(['busy' => $busy, 'fetched_at' => CarbonImmutable::now(), 'last_error' => null]);
            } catch (Throwable $e) {
                if (! $e instanceof MicrosoftException) {
                    report($e);
                }
                $entry->update(['last_error' => $e instanceof MicrosoftException ? $e->getMessage() : __('statamic-booking::cp.microsoft_read_error')]);
                $ok = false;
            }
        }

        return $ok;
    }

    public function refreshStale(int $maxAgeSeconds = 60): void
    {
        $now = CarbonImmutable::now();
        $cutoff = $now->subSeconds(30);
        $due = MicrosoftCalendarEntry::reading()->filter(fn (MicrosoftCalendarEntry $entry) => $entry->account->isConnected()
            && ($entry->fetched_at === null || $entry->fetched_at < $now->subSeconds($maxAgeSeconds))
            && ($entry->attempted_at === null || $entry->attempted_at <= $cutoff))->groupBy('microsoft_id');

        foreach ($due as $entries) {
            $account = $entries->first()?->account;
            // Atomic claim: guests booking in parallel do not all refresh the same account.
            $claimed = MicrosoftCalendarEntry::query()->whereKey($entries->modelKeys())
                ->where(fn ($query) => $query->whereNull('attempted_at')->orWhere('attempted_at', '<=', UtcDateTime::format($cutoff)))
                ->toBase()->update(['attempted_at' => UtcDateTime::format($now)]);

            if ($claimed > 0 && $account !== null) {
                $this->refresh($account);
            }
        }
    }
}
