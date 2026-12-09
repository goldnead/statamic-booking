<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Closure;
use Goldnead\StatamicBooking\Contracts\CalendarWriter;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The one target calendar of each host, across all providers.
 */
class TargetCalendar
{
    /** @return iterable<CalendarWriter> */
    public static function writers(): iterable
    {
        return app()->tagged('statamic-booking.calendar-writers');
    }

    /** The host a call without one means: the default host. */
    public static function host(?Host $host): Host
    {
        return $host ?? Host::default();
    }

    /** @return array{id: int, provider: string, account: string|null, calendar: string}|null */
    public static function current(?Host $host = null): ?array
    {
        foreach (self::writers() as $writer) {
            if (($selected = $writer->selected($host)) !== null) {
                return $selected;
            }
        }

        return null;
    }

    /**
     * Every host with its target, for the provider pages.
     *
     * @return list<array{hostId: int, name: string, target: array{id: int, provider: string, account: string|null, calendar: string}|null}>
     */
    public static function perHost(): array
    {
        return Host::query()->orderBy('id')->get()->map(fn (Host $host) => [
            'hostId' => $host->id, 'name' => $host->name, 'target' => self::current($host),
        ])->all();
    }

    /**
     * What one save of a provider page chooses, as host id => calendar entry id (null: none): the `targets` the page sends,
     * one per host, or the single `target` of an older caller (the target of the calendar's host, or the default host's).
     *
     * @param  array<string, mixed>  $values  The validated request.
     *
     * @template TEntry of Model
     *
     * @param  Collection<array-key, TEntry>  $entries  The provider's calendar entries by id (Google, Microsoft or CalDAV), with their account.
     * @return array<int, int|null>
     */
    public static function choices(array $values, Collection $entries): array
    {
        if (is_array($values['targets'] ?? null) && $values['targets'] !== []) {
            $choices = collect($values['targets'])->mapWithKeys(fn ($id, $hostId) => [(int) $hostId => filled($id) && (int) $id !== 0 ? (int) $id : null])->all();

            // Every key is a host that exists, and a calendar is chosen for the host its own account belongs to: a mismatch
            // must not clear the default host's target (an unknown key) or set another host's (the calendar of someone else).
            $known = Host::query()->whereKey(array_keys($choices))->pluck('id')->all();
            foreach ($choices as $hostId => $id) {
                /** @var GoogleCalendarEntry|MicrosoftCalendarEntry|CalDavCalendarEntry|null $entry */
                $entry = $id === null ? null : $entries[$id];
                if (! in_array($hostId, $known, true) || ($entry !== null && CalendarSubject::hostOfAccount($entry->account)->id !== $hostId)) {
                    throw ValidationException::withMessages(['targets' => __('statamic-booking::cp.targets_invalid')]);
                }
            }

            return $choices;
        }

        $id = ($values['target'] ?? null) === null ? null : (int) $values['target'];

        /** @var GoogleCalendarEntry|MicrosoftCalendarEntry|CalDavCalendarEntry|null $entry */
        $entry = $id === null ? null : $entries[$id];

        return [($entry === null ? Host::default() : CalendarSubject::hostOfAccount($entry->account))->id => $id];
    }

    /**
     * Applies the choices of {@see self::choices()}, each host on its own. `$saveCalendars` (the ticks) runs once, with the first.
     *
     * @param  array<int, int|null>  $choices
     */
    public static function setChoices(string $provider, array $choices, Closure $saveCalendars): void
    {
        if ($choices === []) {
            $saveCalendars();

            return;
        }

        // One unit: a host that fails does not leave the others and the ticks half saved.
        DB::transaction(function () use ($provider, $choices, $saveCalendars): void {
            foreach ($choices as $hostId => $id) {
                self::set($provider, $id, saveCalendars: $saveCalendars, host: Host::query()->find($hostId));
                $saveCalendars = null;
            }
        });
    }

    /**
     * Makes a calendar (or, with `null`, none) the target of a host and takes the host's other targets back.
     * Other hosts are not touched.
     */
    public static function set(string $provider, ?int $id, bool $onlyIfEmpty = false, ?Closure $saveCalendars = null, ?Host $host = null): void
    {
        $writers = [];
        foreach (self::writers() as $writer) {
            $writers[$writer->key()] = $writer;
        }
        $selected = $writers[$provider] ?? throw new InvalidArgumentException('Unknown calendar provider: '.$provider);

        // A calendar is the target of the host its account belongs to. Without a calendar (clearing the choice) the
        // caller says whose target goes, else it is the default host's.
        // With a calendar the account's own host wins: a caller's host that does not match must not clear another host's target.
        $host = $id === null ? $host : $selected->hostOf($id);

        Schedule::ensureLockRow();

        DB::transaction(function () use ($writers, $selected, $id, $onlyIfEmpty, $saveCalendars, $host): void {
            Schedule::lockCurrent();

            if ($onlyIfEmpty) {
                foreach ($writers as $writer) {
                    if ($writer->selected($host) !== null) {
                        return;
                    }
                }
            }

            // Erst den Anbieter des neuen Ziels setzen. Seine Prüfung muss erfolgreich sein,
            // bevor die alte Auswahl zurückgenommen wird.
            $selected->select($id, $host);

            // "Keines" auf einer Anbieterseite entfernt deren Auswahl.
            if ($id !== null) {
                foreach ($writers as $writer) {
                    if ($writer !== $selected) {
                        $writer->select(null, $host);
                    }
                }
            }

            $saveCalendars?->__invoke();
        });
    }
}
