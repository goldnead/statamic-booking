<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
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
            $host = CalendarSubject::resolve($this->externalId)->host;
            $account = MicrosoftCalendarEntry::target($host)?->account;
            if ($account === null) {
                return;
            }

            $sync->sync($this->externalId);
            if (MicrosoftCalendarEntry::writes($host)) {
                ExternalCalendars::removePrevious('microsoft', $this->externalId);
            }
        } catch (MicrosoftException $e) {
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
            $this->record(__('statamic-booking::cp.microsoft_unexpected_write_error'), $account?->id);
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

    private function record(string $message, ?int $accountId = null): void
    {
        Log::warning('statamic-booking: a booking could not be written to Microsoft 365 / Outlook.', [
            'booking_external_id' => $this->externalId,
            'error' => $message,
        ]);

        try {
            $account = $accountId === null
                ? MicrosoftCalendarEntry::selected(CalendarSubject::resolve($this->externalId)->host)?->account
                : MicrosoftConnection::query()->find($accountId);
            if ($account !== null) {
                app(MicrosoftEventSync::class)->recordError($account, $message);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
