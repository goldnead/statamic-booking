<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Closure;
use Goldnead\StatamicBooking\Contracts\CalendarWriter;
use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class TargetCalendar
{
    /** @return iterable<CalendarWriter> */
    public static function writers(): iterable
    {
        return app()->tagged('statamic-booking.calendar-writers');
    }

    /** @return array{id: int, provider: string, account: string|null, calendar: string}|null */
    public static function current(): ?array
    {
        foreach (self::writers() as $writer) {
            if (($selected = $writer->selected()) !== null) {
                return $selected;
            }
        }

        return null;
    }

    public static function set(string $provider, ?int $id, bool $onlyIfEmpty = false, ?Closure $saveCalendars = null): void
    {
        $writers = [];
        foreach (self::writers() as $writer) {
            $writers[$writer->key()] = $writer;
        }
        $selected = $writers[$provider] ?? throw new InvalidArgumentException('Unknown calendar provider: '.$provider);

        Schedule::ensureLockRow();

        DB::transaction(function () use ($writers, $selected, $id, $onlyIfEmpty, $saveCalendars): void {
            Schedule::lockCurrent();

            if ($onlyIfEmpty) {
                foreach ($writers as $writer) {
                    if ($writer->selected() !== null) {
                        return;
                    }
                }
            }

            // Erst den Anbieter des neuen Ziels setzen. Seine Prüfung muss erfolgreich sein,
            // bevor die alte Auswahl zurückgenommen wird.
            $selected->select($id);

            // "Keines" auf einer Anbieterseite entfernt deren Auswahl.
            if ($id !== null) {
                foreach ($writers as $writer) {
                    if ($writer !== $selected) {
                        $writer->select(null);
                    }
                }
            }

            $saveCalendars?->__invoke();
        });
    }
}
