<?php

namespace Goldnead\StatamicBooking\Commands;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Mail\BookingReminderMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendRemindersCommand extends Command
{
    protected $signature = 'statamic:booking:reminders';

    protected $description = 'Queue due reminders for native bookings';

    public function handle(): int
    {
        $now = CarbonImmutable::now()->utc();
        $timestamp = UtcDateTime::format($now);
        $types = EventType::query()->whereNotNull('reminder_minutes_before')->lazyById();

        foreach ($types as $type) {
            $due = Booking::query()->where('event_type_id', $type->id)
                ->whereIn('status', [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED])
                ->whereNull('cancelled_at')
                ->whereNull('reminder_sent_at')
                ->where('scheduled_at', '>', $timestamp)
                ->where('scheduled_at', '<=', UtcDateTime::format($now->addMinutes($type->reminder_minutes_before)));

            foreach ((clone $due)->lazyById() as $booking) {
                $claimed = (clone $due)->whereKey($booking->id)->toBase()->update(['reminder_sent_at' => $timestamp]);
                if ($claimed === 1) {
                    Mail::to($booking->email)->locale(app()->getLocale())->queue(new BookingReminderMail($booking, $type));
                }
            }
        }

        return self::SUCCESS;
    }
}
