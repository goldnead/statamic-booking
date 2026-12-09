<?php

namespace Goldnead\StatamicBooking\Commands;

use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Goldnead\StatamicBooking\Native\CalDav\CalDavAlert;
use Goldnead\StatamicBooking\Native\CalDav\CalDavEventSync;
use Goldnead\StatamicBooking\Native\CalDav\CalDavSync;
use Goldnead\StatamicBooking\Native\CalDav\SyncCalDavEvent;
use Goldnead\StatamicBooking\Native\Calendars\CalendarCatchUp;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Illuminate\Console\Command;
use Throwable;

/**
 * The scheduled upkeep of the CalDAV connections: refresh the busy times, warn the host when they cannot
 * be trusted, and write whatever the queue missed (a retry that ran out, a worker that was down, a
 * connection made after the bookings).
 */
class CalDavSyncCommand extends Command
{
    /** Per run: a first connection with a long backlog is worked off over several runs. */
    private const CATCH_UP_LIMIT = 100;

    protected $signature = 'statamic:booking:caldav {--skip-calendar-list : Use the stored list of calendars}';

    protected $description = 'Refresh the CalDAV calendar lists and busy times and write missing booking events';

    public function handle(CalDavSync $busy, CalDavAlert $alert, CalDavEventSync $events): int
    {
        $accounts = CalDavConnection::accounts();
        if ($accounts->isEmpty()) {
            return self::SUCCESS;
        }

        $ok = true;

        foreach ($accounts as $account) {
            try {
                if (! $account->isConnected()) {
                    continue;
                }
                if (! $this->option('skip-calendar-list')) {
                    $ok = $busy->refreshCalendars($account) && $ok;
                }
                $ok = $busy->refresh($account->fresh() ?? $account) && $ok;
            } catch (Throwable $e) {
                // One account failing must not keep the others from being read.
                report($e);
                $ok = false;
            }
        }

        try {
            $alert->check();
        } catch (Throwable $e) {
            report($e);
        }

        // Every host has its own target: each is brought up to date on its own, sharing the limit of the run.
        $queued = 0;
        foreach (CalDavCalendarEntry::targets() as $target) {
            $queued += $this->catchUp($events, $target, self::CATCH_UP_LIMIT - $queued);
        }

        $this->line(__('statamic-booking::cp.caldav_summary', ['ok' => $ok ? 1 : 0, 'queued' => $queued]));

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function catchUp(CalDavEventSync $events, CalDavCalendarEntry $target, int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }

        return CalendarCatchUp::run(
            'caldav',
            CalendarSubject::hostOfAccount($target->account),
            CalDavEvent::query()->get()->keyBy('booking_external_id'),
            fn (CalendarSubject $subject, ?CalDavEvent $mapping) => $events->isCurrent($subject, $mapping, $target),
            fn (string $key) => SyncCalDavEvent::dispatch($key),
            $limit,
            CalendarCatchUp::since($target->account->catch_up_since),
        );
    }
}
