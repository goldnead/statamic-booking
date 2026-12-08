<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Mail\BookingReminderMail;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class BookingRemindersTest extends TestCase
{
    public function test_only_due_native_appointments_are_queued_once_using_utc(): void
    {
        config(['app.timezone' => 'Europe/Berlin']);
        app()->setLocale('de');
        $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'Europe/Berlin');
        $this->travelTo($now);
        Mail::fake();

        $type = EventType::query()->create([
            'title' => 'Beratung', 'handle' => 'call', 'duration_minutes' => 30,
            'reminder_minutes_before' => 30, 'location_type' => 'link', 'location_value' => 'https://example.test/meeting',
        ]);
        $due = $this->booking($type, $now->addMinutes(30));
        $moved = $this->booking($type, $now->addMinute(), ['status' => Booking::STATUS_RESCHEDULED]);
        $excluded = [
            $this->booking($type, $now->addMinutes(30)->addSecond()),
            $this->booking($type, $now->addMinute(), ['status' => Booking::STATUS_CANCELLED]),
            $this->booking($type, $now->addMinute(), ['event_type_id' => null, 'endpoint' => 'cal']),
            $this->booking($type, $now),
            $this->booking($type, $now->addMinute(), ['status' => Booking::STATUS_REQUESTED]),
            $this->booking($type, $now->addMinute(), ['status' => Booking::STATUS_HELD]),
            $this->booking($type, $now->addMinute(), ['status' => Booking::STATUS_EXPIRED]),
            $this->booking($type, $now->addMinute(), ['endpoint' => 'cal']),
        ];

        $this->artisan('statamic:booking:reminders')->assertSuccessful();
        $this->artisan('statamic:booking:reminders')->assertSuccessful();

        Mail::assertQueuedCount(2);
        $this->assertTrue($moved->fresh()->reminder_sent_at->equalTo($now));
        $this->assertSame('2026-07-01 10:00:00', DB::table($due->getTable())->where('id', $due->id)->value('reminder_sent_at'));
        foreach ($excluded as $booking) {
            $this->assertNull($booking->fresh()->reminder_sent_at);
        }
        Mail::assertQueued(BookingReminderMail::class, fn ($mail) => $mail->appointment === '2026-07-01 12:30 CEST'
            && $mail->hasTo('guest@example.com')
            && str_contains($mail->render(), 'https://example.test/meeting')
            && str_contains($mail->render(), 'Absagen oder verschieben über den Link aus deiner Bestätigungsmail'));
    }

    public function test_rescheduling_a_reminded_booking_creates_an_unreminded_booking(): void
    {
        Mail::fake();
        $now = CarbonImmutable::parse('2026-07-01T10:00:00Z');
        $this->travelTo($now);
        Schedule::current()->update(['weekly' => ['fri' => [['10:00', '12:00']]]]);
        $type = EventType::query()->create(['title' => 'Call', 'handle' => 'call', 'duration_minutes' => 30]);
        $old = $this->booking($type, CarbonImmutable::parse('2026-07-03T08:00:00Z'), ['reminder_sent_at' => $now]);

        $new = app(BookingService::class)->reschedule($old, CarbonImmutable::parse('2026-07-03T08:30:00Z'))['booking'];

        $this->assertNull($new->refresh()->reminder_sent_at);
        $this->assertTrue($old->fresh()->reminder_sent_at->equalTo($now));
    }

    public function test_reminders_are_scheduled_every_five_minutes(): void
    {
        $event = collect(app(ConsoleSchedule::class)->events())->first(fn ($event) => str_contains($event->command, 'statamic:booking:reminders'));
        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    private function booking(EventType $type, CarbonImmutable $start, array $attributes = []): Booking
    {
        return Booking::query()->create($attributes + [
            'endpoint' => 'native:call',
            'external_id' => (string) Str::uuid(),
            'event_type_id' => $type->id,
            'scheduled_at' => $start,
            'duration_minutes' => 30,
            'status' => Booking::STATUS_BOOKED,
            'name' => 'Guest',
            'email' => 'guest@example.com',
            'timezone' => 'Europe/Berlin',
        ]);
    }
}
