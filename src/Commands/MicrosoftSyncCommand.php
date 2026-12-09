<?php

namespace Goldnead\StatamicBooking\Commands;

use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Goldnead\StatamicBooking\Native\Calendars\CalendarCatchUp;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftAlert;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftEventSync;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftSync;
use Goldnead\StatamicBooking\Native\Microsoft\SyncMicrosoftEvent;
use Illuminate\Console\Command;
use Throwable;

/**
 * The scheduled upkeep of the Microsoft connection: refresh the busy times, warn the
 * host when they cannot be trusted, and write whatever the queue missed (a retry
 * that ran out, a worker that was down, a connection made after the bookings).
 */
class MicrosoftSyncCommand extends Command
{
    /** Per run: a first connection with a long backlog is worked off over several runs. */
    private const CATCH_UP_LIMIT = 100;

    protected $signature = 'statamic:booking:microsoft {--skip-calendar-list : Use the stored list of calendars}';

    protected $description = 'Refresh the Outlook calendar list and busy times and write missing booking events';

    public function handle(MicrosoftSync $busy, MicrosoftAlert $alert, MicrosoftEventSync $events): int
    {
        $accounts = MicrosoftConnection::accounts();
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
                $ok = $busy->refresh($account) && $ok;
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
        foreach (MicrosoftCalendarEntry::targets() as $target) {
            $queued += $this->catchUp($events, $target, self::CATCH_UP_LIMIT - $queued);
        }

        $this->line(__('statamic-booking::cp.microsoft_summary', ['ok' => $ok ? 1 : 0, 'queued' => $queued]));

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function catchUp(MicrosoftEventSync $events, MicrosoftCalendarEntry $target, int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }

        return CalendarCatchUp::run(
            'microsoft',
            CalendarSubject::hostOfAccount($target->account),
            MicrosoftEvent::query()->get()->keyBy('booking_external_id'),
            fn (CalendarSubject $subject, ?MicrosoftEvent $mapping) => $events->isCurrent($subject, $mapping, $target),
            fn (string $key) => SyncMicrosoftEvent::dispatch($key),
            $limit,
            CalendarCatchUp::since($target->account->catch_up_since),
        );
    }
}
