<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\RefreshesBusySource;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Goldnead\StatamicBooking\Native\Conference\SyncZoomMeeting;
use Goldnead\StatamicBooking\Native\Conference\ZoomMeetingSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExternalCalendars
{
    public static function booking(Booking $booking): void
    {
        if (! $booking->isNative()) {
            return;
        }

        $externalId = $booking->external_id;

        DB::afterCommit(function () use ($externalId): void {
            try {
                // A Zoom meeting follows the booking as well (made, moved, deleted), whatever the calendar target is.
                $current = Booking::query()->where('external_id', $externalId)->first();
                if ($current !== null && (Conference::provider($current) === Conference::ZOOM || (Conference::state($current)['provider'] ?? null) === Conference::ZOOM)
                    && ! ZoomMeetingSync::isCurrent($current)) {
                    self::queue(new SyncZoomMeeting($externalId));
                }

                // One job per event this booking is part of: its own, the session's (a group guest) or one for each
                // participant (a collective booking). Each goes to the first writer that has a target for its host.
                $subjects = $current === null ? [CalendarSubject::resolve($externalId)] : CalendarSubject::subjectsFor($current);
                foreach ($subjects as $subject) {
                    $queued = false;
                    foreach (TargetCalendar::writers() as $writer) {
                        if (! $writer->writes($subject->host)) {
                            continue;
                        }

                        // A booking from before the account was connected waits for the host's "write now": confirming,
                        // paying or cancelling it is no reason to put it into the new calendar on its own.
                        $since = $writer->catchUpSince($subject->host);
                        if ($since === null || ! CalendarCatchUp::holdsBack($subject, $since, $writer->hasMapping($subject->key))) {
                            self::queue($writer->job($subject->key));
                            $queued = true;
                        }

                        break;
                    }

                    // A host without a target any more still has the event it was given: the job takes it out when it must go.
                    if (! $queued) {
                        foreach (TargetCalendar::writers() as $writer) {
                            if ($writer->hasMapping($subject->key)) {
                                self::queue($writer->job($subject->key));
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                Log::warning('statamic-booking: the calendar sync could not be queued.', [
                    'booking_external_id' => $externalId,
                    'exception' => $e::class,
                ]);
            }
        });
    }

    /**
     * The lock every sync job of one event shares (calendar writers and, for a booking, the Zoom meeting), also taken by the
     * immediate attempt. `$key` is a calendar key ({@see CalendarSubject}); a booking's is its `external_id`.
     */
    public static function lockKey(string $key): string
    {
        // The key Laravel's `WithoutOverlapping($key)->shared()` takes with its default prefix.
        return (new WithoutOverlapping($key))->shared()->getLockKey(new \stdClass);
    }

    public static function queue(ShouldQueue $job): void
    {
        $pending = dispatch($job);
        if (config('queue.connections.'.config('queue.default').'.driver') === 'sync' && ! app()->runningInConsole()) {
            $pending->afterResponse();
        }

        // PendingDispatch dispatches in its destructor. Catch dispatch errors here too.
        unset($pending);
    }

    /** Total seconds a guest request waits for providers; later ones fall back to their cache and health rule. */
    public const REFRESH_BUDGET_SECONDS = 8;

    public static function refreshStale(int $maxAgeSeconds, int $budgetSeconds = self::REFRESH_BUDGET_SECONDS): void
    {
        $deadline = CarbonImmutable::now()->addSeconds($budgetSeconds);

        foreach (app()->tagged('statamic-booking.busy-sources') as $source) {
            if (CarbonImmutable::now() >= $deadline) {
                // Each provider has its own timeout; their sum must not stretch the guest request.
                break;
            }

            if ($source instanceof RefreshesBusySource) {
                try {
                    $source->refreshStale($maxAgeSeconds);
                } catch (Throwable $e) {
                    // Bei einem Fehler entscheiden der Cache der Quelle und dessen Gesundheitsregel.
                    report($e);
                }
            }
        }
    }

    /**
     * Keys that another provider still holds an event for, while `$provider` is now the target of their host (of `$host`, when given).
     *
     * @return iterable<string>
     */
    public static function previousBookings(string $provider, ?Host $host = null): iterable
    {
        foreach (TargetCalendar::writers() as $writer) {
            if ($writer->key() === $provider) {
                continue;
            }

            foreach ($writer->mappedBookings() as $key) {
                $subject = CalendarSubject::resolve($key);
                if ((TargetCalendar::current($subject->host)['provider'] ?? null) === $provider && ($host === null || $subject->host->id === $host->id)) {
                    yield $key;
                }
            }
        }
    }

    /** Erst aufräumen, wenn der neue Anbieter den gewünschten Zustand geschrieben hat. */
    public static function removePrevious(string $provider, string $key): void
    {
        if ((TargetCalendar::current(CalendarSubject::resolve($key)->host)['provider'] ?? null) !== $provider) {
            return;
        }

        foreach (TargetCalendar::writers() as $writer) {
            if ($writer->key() !== $provider) {
                try {
                    $writer->remove($key);
                } catch (Throwable $e) {
                    // Die Zuordnung bleibt für den nächsten Abgleich erhalten.
                    report($e);
                }
            }
        }
    }
}
