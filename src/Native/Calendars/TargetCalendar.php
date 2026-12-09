<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Closure;
use Goldnead\StatamicBooking\Contracts\CalendarWriter;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Support\Facades\DB;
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
