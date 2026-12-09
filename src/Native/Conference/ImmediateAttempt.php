<?php

namespace Goldnead\StatamicBooking\Native\Conference;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Calendars\ExternalCalendars;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Goldnead\StatamicBooking\Native\Google\GoogleEventSync;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftEventSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one try right after a booking commits, so the link is in the first mail. It has at most
 * {@see ConferenceBudget::SECONDS} seconds for all calls together and never throws: when it does not get
 * through, the booking goes on without a link (`meta.conference.status = pending`) and the queued jobs and the
 * catch-up command finish the work; the guest then gets the link in a short follow-up mail.
 *
 * It takes the same lock as the queued sync jobs of the booking, so it cannot run next to one of them.
 */
final class ImmediateAttempt
{
    public static function run(Booking $booking): void
    {
        $provider = Conference::wants($booking);
        if ($provider === null) {
            return;
        }

        try {
            if (($problem = Conference::problem($provider, CalendarSubject::forBooking($booking)->host)) !== null) {
                Conference::record($booking, ['provider' => $provider, 'status' => 'failed', 'error' => $problem]);

                return;
            }

            $state = Conference::state($booking);
            if (! isset($state['status'])) {
                Conference::record($booking, ['provider' => $provider, 'status' => 'pending']);
            }

            $lock = Cache::lock(ExternalCalendars::lockKey($booking->external_id), 15);
            if (! $lock->get()) {
                // A queued job of this booking is at work: it brings the link, the follow-up mail tells the guest.
                return;
            }

            $hadLink = filled($booking->meeting_url);

            try {
                Conference::$inline = true;
                ConferenceBudget::within(ConferenceBudget::SECONDS, fn () => self::provision($provider, $booking));
            } finally {
                Conference::$inline = false;
                $lock->release();
            }

            self::calendarCatchesUp($provider, $booking->external_id, $hadLink);
        } catch (ZoomException $e) {
            Log::info('statamic-booking: the immediate Zoom attempt did not get through.', ['booking_external_id' => $booking->external_id, 'status' => $e->status]);
            try {
                Conference::fail($booking->external_id, $e->reason ?? ($e->configuration ? 'zoom_rejected' : $e->getMessage()), final: ! $e->retryable, detail: $e->getMessage());
            } catch (Throwable $inner) {
                report($inner);
            }
        } catch (Throwable $e) {
            // Budget used up, provider down, token revoked: the queue goes on from here.
            Log::info('statamic-booking: the immediate meeting attempt did not get through.', [
                'booking_external_id' => $booking->external_id,
                'exception' => $e::class,
            ]);
        }

        // The mail that follows reads the link from this very instance.
        try {
            $booking->refresh();
        } catch (Throwable) {
            // The row is gone (pruned): nothing to read.
        }
    }

    /**
     * A Zoom link that was made only now is not in a calendar event that the booking's own calendar job wrote before
     * this attempt ran (the job does not wait for it). Such an event is written again, after the lock is let go;
     * a job that has not run yet writes the link anyway, so nothing is queued then.
     */
    private static function calendarCatchesUp(string $provider, string $externalId, bool $hadLink): void
    {
        if ($provider !== Conference::ZOOM || $hadLink) {
            return;
        }

        $fresh = Booking::query()->where('external_id', $externalId)->first();
        if ($fresh === null || blank($fresh->meeting_url)) {
            return;
        }

        foreach (TargetCalendar::writers() as $writer) {
            if ($writer->writes(CalendarSubject::forBooking($fresh)->host) && $writer->hasMapping($externalId)) {
                ExternalCalendars::booking($fresh);

                return;
            }
        }
    }

    private static function provision(string $provider, Booking $booking): void
    {
        $id = $booking->external_id;

        match ($provider) {
            Conference::ZOOM => ZoomMeetingSync::isCurrent($booking) ? null : app(ZoomMeetingSync::class)->sync($id),
            Conference::MEET => Conference::needsLink($booking, $provider) ? app(GoogleEventSync::class)->sync($id) : null,
            Conference::TEAMS => Conference::needsLink($booking, $provider) ? app(MicrosoftEventSync::class)->sync($id) : null,
            default => null,
        };
    }
}
