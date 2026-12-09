<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Calendars\ExternalCalendars;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one booking to the CalDAV target calendar after the booking was committed. A failure is
 * reported (log, `write_error` on the account), never thrown into the booking.
 */
class SyncCalDavEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    public function __construct(public readonly string $externalId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800, 3600];
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->externalId))->shared()->releaseAfter(30)->expireAfter(300)];
    }

    public function handle(CalDavEventSync $sync): void
    {
        $account = null;
        try {
            $host = CalendarSubject::resolve($this->externalId)->host;
            $account = CalDavCalendarEntry::target($host)?->account;
            if ($account === null) {
                return;
            }

            $sync->sync($this->externalId);
            if (CalDavCalendarEntry::writes($host)) {
                ExternalCalendars::removePrevious('caldav', $this->externalId);
            }
        } catch (CalDavException $e) {
            $this->record($e->getMessage(), $account?->id);
            if ($e->retryable && ! $this->onSyncQueue()) {
                if ($e->retryAfter !== null && $this->attempts() < $this->tries) {
                    $delay = $this->backoff()[$this->attempts() - 1] ?? 30;
                    $this->release(max($delay, $e->retryAfter));

                    return;
                }

                throw $e;
            }
        } catch (Throwable $e) {
            if (! $this->onSyncQueue()) {
                throw $e;
            }

            report($e);
            $this->record(__('statamic-booking::cp.caldav_unexpected_write_error'), $account?->id);
        }
    }

    public function failed(Throwable $e): void
    {
        $this->record($e instanceof CalDavException ? $e->getMessage() : __('statamic-booking::cp.caldav_unexpected_write_error'));
    }

    private function onSyncQueue(): bool
    {
        return $this->job === null || $this->job instanceof SyncJob;
    }

    private function record(string $message, ?int $accountId = null): void
    {
        Log::warning('statamic-booking: a booking could not be written to the CalDAV calendar.', [
            'booking_external_id' => $this->externalId,
            'error' => $message,
        ]);

        try {
            $account = $accountId === null
                ? CalDavCalendarEntry::selected(CalendarSubject::resolve($this->externalId)->host)?->account
                : CalDavConnection::query()->find($accountId);
            if ($account !== null) {
                app(CalDavEventSync::class)->recordError($account, $message);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
