<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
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
 * Writes one event to the host's Google calendar, after the booking is committed. The event is a booking, a group
 * session or one participant of a collective booking; `$externalId` is its key ({@see CalendarSubject}).
 *
 * Out of the booking transaction on purpose: a Google outage, a revoked token or a
 * rate limit must never turn a committed booking into an error for the guest.
 * Retried with growing pauses; what Google rejects for good is recorded on the
 * connection (the CP shows it) instead of being retried for ever.
 *
 * Needs a real queue worker to retry. On the `sync` queue there is no retry: the job
 * records the failure and `statamic:booking:google` (scheduled every ten minutes)
 * puts the calendar right later, because it only looks at what differs.
 */
class SyncGoogleEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    public function __construct(public readonly string $externalId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800, 3600];
    }

    /** One booking at a time: a "booked" and a "cancelled" job must not overtake each other. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->externalId))->shared()->releaseAfter(30)->expireAfter(300)];
    }

    public function handle(GoogleEventSync $sync): void
    {
        try {
            $sync->sync($this->externalId);
            if (GoogleCalendarEntry::writes(CalendarSubject::resolve($this->externalId)->host)) {
                ExternalCalendars::removePrevious('google', $this->externalId);
            }
        } catch (GoogleReauthRequired) {
            // Nothing to retry: the host has to connect again, then the catch-up run writes it.
            $this->record('Google needs a new authorisation.');
        } catch (GoogleException $e) {
            if ($e->retryable && ! $this->onSyncQueue()) {
                throw $e;
            }

            $this->record($e->getMessage());
        } catch (Throwable $e) {
            if (! $this->onSyncQueue()) {
                throw $e;
            }

            // Run inline after the commit: it must not surface as an error in the guest's request.
            report($e);
            $this->record('Unexpected error while writing to Google Calendar.');
        }
    }

    public function failed(Throwable $e): void
    {
        $this->record($e->getMessage());
    }

    private function onSyncQueue(): bool
    {
        return $this->job === null || $this->job instanceof SyncJob;
    }

    /**
     * The account a failure is blamed on: the target of the event's host. When the booking or session behind the key is
     * gone there is no such host (the default host only stands in), and the account that holds the event is the one that failed.
     */
    private function account(): ?GoogleConnection
    {
        $subject = CalendarSubject::resolve($this->externalId);
        if ($subject->hostKnown) {
            return GoogleCalendarEntry::target($subject->host)?->account;
        }

        $holder = GoogleEvent::query()->where('booking_external_id', $this->externalId)->value('google_id');

        return $holder === null ? null : GoogleConnection::query()->find($holder);
    }

    private function record(string $message): void
    {
        Log::warning('statamic-booking: a booking could not be written to Google Calendar.', [
            'booking_external_id' => $this->externalId,
            'error' => $message,
        ]);

        try {
            $this->account()?->forceFill([
                'write_error' => mb_substr($message, 0, 500),
                'write_failed_at' => CarbonImmutable::now(),
            ])->save();
        } catch (Throwable $e) {
            // The log line above is the record then: this must not turn into an error in the guest's request.
            report($e);
        }
    }
}
