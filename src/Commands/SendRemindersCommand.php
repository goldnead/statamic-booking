<?php

namespace Goldnead\StatamicBooking\Commands;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\Mail\BookingReminderMail;
use Illuminate\Console\Command;
use Throwable;

class SendRemindersCommand extends Command
{
    protected $signature = 'statamic:booking:reminders';

    protected $description = 'Queue due reminders for native bookings';

    public function handle(BookingMailer $mailer): int
    {
        $now = CarbonImmutable::now()->utc();
        $timestamp = UtcDateTime::format($now);
        $due = 0;
        $sent = 0;
        $failed = 0;

        $query = Booking::query()->with('eventType')->whereNotNull('event_type_id')
            ->whereIn('status', [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED])
            ->where('endpoint', 'like', 'native:%')
            ->whereNotNull('email')
            ->whereNull('cancelled_at')
            ->whereNull('reminder_sent_at')
            ->where('scheduled_at', '>', $timestamp);

        foreach ((clone $query)->lazyById() as $booking) {
            $type = $booking->snapshot();
            if ($booking->email === null || $booking->scheduled_at === null || $type === null
                || $type->reminder_minutes_before === null
                || $booking->scheduled_at > $now->addMinutes($type->reminder_minutes_before)) {
                continue;
            }

            $claimed = (clone $query)->whereKey($booking->id)
                ->where('scheduled_at', UtcDateTime::format($booking->scheduled_at))
                ->toBase()->update(['reminder_sent_at' => $timestamp]);
            if ($claimed !== 1) {
                continue;
            }

            $due++;

            try {
                $queued = $mailer->queue($booking, $booking->email, new BookingReminderMail($booking, $type));
            } catch (Throwable $e) {
                report($e);
                $queued = false;
            }

            if ($queued) {
                $sent++;

                continue;
            }

            // Give the claim back, otherwise the guest never gets the
            // reminder and nothing says so. The next run tries again for
            // as long as the appointment is still ahead.
            $failed++;
            Booking::query()->whereKey($booking->id)->toBase()->update(['reminder_sent_at' => null]);
        }

        $this->line(__('statamic-booking::native.reminders_summary', ['due' => $due, 'sent' => $sent, 'failed' => $failed]));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
