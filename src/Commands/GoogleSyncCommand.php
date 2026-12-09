<?php

namespace Goldnead\StatamicBooking\Commands;

use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Native\Calendars\CalendarCatchUp;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Google\GoogleAlert;
use Goldnead\StatamicBooking\Native\Google\GoogleEventSync;
use Goldnead\StatamicBooking\Native\Google\GoogleSync;
use Goldnead\StatamicBooking\Native\Google\SyncGoogleEvent;
use Illuminate\Console\Command;
use Throwable;

/**
 * The scheduled upkeep of the Google connection: refresh the busy times, warn the
 * host when they cannot be trusted, and write whatever the queue missed (a retry
 * that ran out, a worker that was down, a connection made after the bookings).
 */
class GoogleSyncCommand extends Command
{
    /** Per run: a first connection with a long backlog is worked off over several runs. */
    private const CATCH_UP_LIMIT = 100;

    protected $signature = 'statamic:booking:google';

    protected $description = 'Refresh the Google Calendar busy times and write missing booking events';

    public function handle(GoogleSync $busy, GoogleAlert $alert, GoogleEventSync $events): int
    {
        $accounts = GoogleConnection::accounts();
        if ($accounts->isEmpty()) {
            return self::SUCCESS;
        }

        $ok = true;

        foreach ($accounts as $account) {
            try {
                if ($account->isConnected() && GoogleCalendarEntry::query()->forAccount($account)->where('read_busy', true)->exists()) {
                    $ok = $busy->refresh($account) && $ok;
                }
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
        foreach (GoogleCalendarEntry::targets() as $target) {
            $queued += $this->catchUp($events, $target, self::CATCH_UP_LIMIT - $queued);
        }

        $this->line(__('statamic-booking::cp.google_summary', ['ok' => $ok ? 1 : 0, 'queued' => $queued]));

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function catchUp(GoogleEventSync $events, GoogleCalendarEntry $target, int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }

        return CalendarCatchUp::run(
            'google',
            CalendarSubject::hostOfAccount($target->account),
            GoogleEvent::query()->get()->keyBy('booking_external_id'),
            fn (CalendarSubject $subject, ?GoogleEvent $mapping) => $events->isCurrent($subject, $mapping, $target),
            fn (string $key) => SyncGoogleEvent::dispatch($key),
            $limit,
            CalendarCatchUp::since($target->account->catch_up_since),
        );
    }
}
