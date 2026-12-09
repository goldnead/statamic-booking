<?php

namespace Goldnead\StatamicBooking\Native\Conference;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\MaxAttemptsExceededException;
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
class SyncZoomMeeting implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Seconds the "one waiting job per booking" lock holds at most, should a worker die before it picks the job up. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly string $externalId) {}

    /**
     * One waiting job per booking: the catch-up (every ten minutes) and the calendar hooks may ask again and again while a
     * job waits for its retry; the job states the wanted end result, so one is enough. The lock is let go when the job
     * starts, so a change that comes while it runs is not lost.
     */
    public function uniqueId(): string
    {
        return $this->externalId;
    }

    /**
     * A time, not a number of tries: the lock of the booking (WithoutOverlapping) also releases the job, and every
     * release uses up a try without any call to Zoom having been made.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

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

            // A refusal of the setup (wrong credentials, missing scope) is one code, tried again by the catch-up after a pause.
            $this->record($e->getMessage(), final: ! $e->retryable, code: $e->reason ?? ($e->configuration ? 'zoom_rejected' : null));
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
        if ($e instanceof MaxAttemptsExceededException) {
            // The time ran out without Zoom ever having said no (the lock of the booking kept the job waiting): nothing
            // is settled, the booking stays pending and the catch-up goes on.
            $this->record('The Zoom meeting was not made in time.', final: false);

            return;
        }

        $this->record($e instanceof ZoomException ? $e->getMessage() : 'Zoom meeting could not be made.', final: true, code: $e instanceof ZoomException ? ($e->reason ?? ($e->configuration ? 'zoom_rejected' : null)) : null);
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
            Conference::fail($this->externalId, $code ?? $message, $final, $code !== null ? $message : null);
        } catch (Throwable $e) {
            // The log line above is the record then: this must not turn into an error in the guest's request.
            report($e);
        }
    }
}
