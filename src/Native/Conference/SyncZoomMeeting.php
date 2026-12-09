<?php

namespace Goldnead\StatamicBooking\Native\Conference;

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
 * Makes, moves or deletes the Zoom meeting of one booking, after the booking is committed.
 *
 * Out of the booking transaction on purpose: a Zoom outage or a revoked app must never turn a committed booking
 * into an error for the guest. Retried with growing pauses; what Zoom rejects for good is written onto the booking
 * (`meta.conference.error`, the CP shows it) instead of being retried for ever. On the `sync` queue there is no
 * retry: the booking stays `pending` and `statamic:booking:conferences` (every ten minutes) tries again.
 */
class SyncZoomMeeting implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    public function __construct(public readonly string $externalId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800, 3600];
    }

    /** The lock of the calendar jobs of the same booking: they all write `meta`, one at a time. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->externalId))->shared()->releaseAfter(30)->expireAfter(300)];
    }

    public function handle(ZoomMeetingSync $sync): void
    {
        try {
            $sync->sync($this->externalId);
        } catch (ZoomException $e) {
            if ($e->retryable && ! $this->onSyncQueue()) {
                throw $e;
            }

            $this->record($e->getMessage(), final: ! $e->retryable, code: $e->reason);
        } catch (Throwable $e) {
            if (! $this->onSyncQueue()) {
                throw $e;
            }

            report($e);
            $this->record('Unexpected error while making the Zoom meeting.', final: false);
        }
    }

    public function failed(Throwable $e): void
    {
        $this->record($e instanceof ZoomException ? $e->getMessage() : 'Zoom meeting could not be made.', final: true);
    }

    private function onSyncQueue(): bool
    {
        return $this->job === null || $this->job instanceof SyncJob;
    }

    private function record(string $message, bool $final, ?string $code = null): void
    {
        Log::warning('statamic-booking: a Zoom meeting could not be written.', [
            'booking_external_id' => $this->externalId,
            'error' => $message,
        ]);

        try {
            Conference::fail($this->externalId, $code ?? $message, $final);
        } catch (Throwable $e) {
            // The log line above is the record then: this must not turn into an error in the guest's request.
            report($e);
        }
    }
}
