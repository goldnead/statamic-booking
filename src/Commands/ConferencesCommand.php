<?php

namespace Goldnead\StatamicBooking\Commands;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Calendars\ExternalCalendars;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Goldnead\StatamicBooking\Native\Conference\SyncZoomMeeting;
use Goldnead\StatamicBooking\Native\Conference\ZoomMeetingSync;
use Illuminate\Console\Command;
use Throwable;

/**
 * Catch-up for video meetings: makes the ones a job missed (a retry that ran out, a worker that was down, a
 * provider set up after the bookings), gives up on the ones that never came after a few hours (the host is told
 * once), and deletes Zoom meetings of bookings that were cancelled while Zoom was out of reach.
 */
class ConferencesCommand extends Command
{
    /** Per run, so a long backlog is worked off over several runs. */
    private const LIMIT = 100;

    /** About what the queue's retry steps (30 s up to one hour) add up to. */
    private const GIVE_UP_AFTER_HOURS = 3;

    protected $signature = 'statamic:booking:conferences';

    protected $description = 'Make missing video meeting links and delete meetings of cancelled bookings';

    public function handle(): int
    {
        $queued = 0;

        $upcoming = Booking::query()->where('endpoint', 'like', 'native:%')->whereNotNull('event_type_id')
            ->whereIn('status', [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED])
            ->whereNull('cancelled_at')
            ->where('scheduled_at', '>=', UtcDateTime::format(CarbonImmutable::now()->subDay()))
            // The provider sits in the snapshot JSON, whose spacing differs between databases: it is checked in PHP.
            ->where('type_snapshot', 'like', '%conference_provider%');

        foreach ($upcoming->lazyById() as $booking) {
            if ($queued >= self::LIMIT) {
                break;
            }

            try {
                $queued += $this->catchUp($booking);
            } catch (Throwable $e) {
                // One broken booking must not keep the others from getting their link.
                report($e);
            }
        }

        // Bookings that are over but still own a Zoom meeting. Not bounded by the appointment's date: a meeting that is
        // still there (a conference id on the booking) is deleted however old the booking is, until prune removes the row.
        $closed = Booking::query()->where('endpoint', 'like', 'native:%')
            ->where(fn ($query) => $query->whereNotNull('cancelled_at')->orWhereIn('status', [Booking::STATUS_CANCELLED, Booking::STATUS_REJECTED, Booking::STATUS_EXPIRED]))
            ->where('meta', 'like', '%"conference"%');

        foreach ($closed->lazyById() as $booking) {
            if ($queued >= self::LIMIT) {
                break;
            }

            if (! ZoomMeetingSync::isCurrent($booking)) {
                SyncZoomMeeting::dispatch($booking->external_id);
                $queued++;
            }
        }

        $this->line(__('statamic-booking::cp.conferences_summary', ['queued' => $queued]));

        return self::SUCCESS;
    }

    private function catchUp(Booking $booking): int
    {
        $provider = Conference::provider($booking);
        if ($provider === null) {
            return 0;
        }

        $state = Conference::state($booking);
        $status = $state['status'] ?? null;

        if ($status === 'failed') {
            // A missing setup mends itself: once it is there, the booking is tried again. A refusal by the provider
            // (`zoom_rejected`, a wrong key or a missing right) cannot be read from the setup, so it is tried again
            // after a pause; the host was told once already.
            $error = $state['error'] ?? null;
            if (! in_array($error, Conference::SETUP_ERRORS, true) || Conference::problem($provider, CalendarSubject::forBooking($booking)->host) !== null) {
                return 0;
            }
            $pause = Conference::RETRY_AFTER_MINUTES[$error] ?? null;
            if ($pause !== null && isset($state['failed_at']) && CarbonImmutable::parse($state['failed_at'])->addMinutes($pause)->isFuture()) {
                return 0;
            }
            Conference::record($booking, ['status' => 'pending', 'error' => null]);
            $booking->refresh();
        }

        if ($provider === Conference::ZOOM) {
            if (ZoomMeetingSync::isCurrent($booking)) {
                return 0;
            }
            if (($problem = Conference::problem($provider, CalendarSubject::forBooking($booking)->host)) !== null) {
                Conference::record($booking, ['status' => 'failed', 'error' => $problem]);

                return 0;
            }
            SyncZoomMeeting::dispatch($booking->external_id);

            return 1;
        }

        if (! Conference::needsLink($booking, $provider)) {
            return 0;
        }

        if (($problem = Conference::problem($provider, CalendarSubject::forBooking($booking)->host)) !== null) {
            Conference::record($booking, ['provider' => $provider, 'status' => 'failed', 'error' => $problem]);

            return 0;
        }

        $since = isset($state['created_at']) ? CarbonImmutable::parse($state['created_at']) : null;
        if ($since !== null && $since->addHours(self::GIVE_UP_AFTER_HOURS)->isPast()) {
            Conference::record($booking, ['status' => 'failed', 'error' => 'timeout']);

            return 0;
        }

        if ($since === null) {
            Conference::record($booking, ['provider' => $provider, 'status' => 'pending']);
        }

        // The calendar job writes the event and brings the link with it.
        ExternalCalendars::booking($booking);

        return 1;
    }
}
