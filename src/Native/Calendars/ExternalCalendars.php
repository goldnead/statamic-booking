<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\RefreshesBusySource;
use Goldnead\StatamicBooking\Models\Booking;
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
                foreach (TargetCalendar::writers() as $writer) {
                    if (! $writer->writes()) {
                        continue;
                    }

                    $pending = dispatch($writer->job($externalId));
                    if (config('queue.connections.'.config('queue.default').'.driver') === 'sync' && ! app()->runningInConsole()) {
                        $pending->afterResponse();
                    }

                    // PendingDispatch dispatches in its destructor. Catch dispatch errors here too.
                    unset($pending);

                    return;
                }
            } catch (Throwable $e) {
                Log::warning('statamic-booking: the calendar sync could not be queued.', [
                    'booking_external_id' => $externalId,
                    'exception' => $e::class,
                ]);
            }
        });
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

    /** @return iterable<string> */
    public static function previousBookings(string $provider): iterable
    {
        foreach (TargetCalendar::writers() as $writer) {
            if ($writer->key() !== $provider) {
                yield from $writer->mappedBookings();
            }
        }
    }

    /** Erst aufräumen, wenn der neue Anbieter den gewünschten Zustand geschrieben hat. */
    public static function removePrevious(string $provider, string $externalId): void
    {
        if ((TargetCalendar::current()['provider'] ?? null) !== $provider) {
            return;
        }

        foreach (TargetCalendar::writers() as $writer) {
            if ($writer->key() !== $provider) {
                try {
                    $writer->remove($externalId);
                } catch (Throwable $e) {
                    // Die Zuordnung bleibt für den nächsten Abgleich erhalten.
                    report($e);
                }
            }
        }
    }
}
