<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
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

class SyncMicrosoftEvent implements ShouldQueue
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

    public function handle(MicrosoftEventSync $sync): void
    {
        $account = null;
        try {
            $subject = CalendarSubject::resolve($this->externalId);
            // No `return` without a target: a host that left Outlook (or a booking that is gone) still has an event to take out.
            // The sync decides what there is to do; an error it meets is blamed on the account that holds the event.
            $account = $subject->hostKnown ? MicrosoftCalendarEntry::target($subject->host)?->account : null;

            $sync->sync($this->externalId);
            if ($account !== null && MicrosoftCalendarEntry::writes($subject->host)) {
                ExternalCalendars::removePrevious('microsoft', $this->externalId);
            }
        } catch (MicrosoftException $e) {
            $this->record($e->getMessage());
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
            $this->record(__('statamic-booking::cp.microsoft_unexpected_write_error'));
        }
    }

    public function failed(Throwable $e): void
    {
        $this->record($e instanceof MicrosoftException ? $e->getMessage() : __('statamic-booking::cp.microsoft_unexpected_write_error'));
    }

    private function onSyncQueue(): bool
    {
        return $this->job === null || $this->job instanceof SyncJob;
    }

    /**
     * The account a failure is blamed on: the one that holds the event. After a change of host (or of the host's target) that
     * is not the account the event's host has now: taking the old event out is what failed, not writing to the new target.
     * Without an event there is nothing held yet, and the calendar the event's host chose is the one. When the booking or
     * session behind the key is gone there is no such host (the default host only stands in) and no account to blame.
     */
    private function account(): ?MicrosoftConnection
    {
        $holder = MicrosoftEvent::query()->where('booking_external_id', $this->externalId)->value('microsoft_id');
        if ($holder !== null && ($account = MicrosoftConnection::query()->find($holder)) !== null) {
            return $account;
        }

        $subject = CalendarSubject::resolve($this->externalId);

        return $subject->hostKnown ? MicrosoftCalendarEntry::selected($subject->host)?->account : null;
    }

    private function record(string $message): void
    {
        Log::warning('statamic-booking: a booking could not be written to Microsoft 365 / Outlook.', [
            'booking_external_id' => $this->externalId,
            'error' => $message,
        ]);

        try {
            $account = $this->account();
            if ($account !== null) {
                app(MicrosoftEventSync::class)->recordError($account, $message);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
