<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;

/**
 * W2-5: a collective appointment needs every required host at once; optional hosts join when they are free.
 */
class CollectiveBookingTest extends TestCase
{
    private Host $a;

    private Host $b;

    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'a@example.com', 'app.url' => 'http://localhost']);
        Mail::fake();

        Schedule::current()->update(['timezone' => 'UTC', 'weekly' => ['tue' => [['09:00', '13:00']]]]);
        $this->a = Host::default();
        $this->b = Host::query()->create(['name' => 'Bea', 'email' => 'b@example.com']);
        Schedule::forHost($this->b)->update(['timezone' => 'UTC', 'weekly' => ['tue' => [['11:00', '15:00']]]]);

        $this->type = EventType::create([
            'handle' => 'duo', 'title' => 'Duo', 'kind' => EventType::KIND_COLLECTIVE,
            'duration_minutes' => 60, 'slot_interval_minutes' => 60, 'location_value' => 'https://meeting.example.com',
        ]);
        $this->type->hosts()->attach([$this->a->id => ['required' => true], $this->b->id => ['required' => true]]);
    }

    #[Test]
    public function only_the_common_hours_are_offered(): void
    {
        $this->assertSame(['11:00', '12:00'], $this->starts());
    }

    #[Test]
    public function a_block_of_one_host_removes_the_slot_for_everybody(): void
    {
        Block::query()->create([
            'host_id' => $this->b->id, 'starts_at' => '2026-12-08 11:30:00', 'ends_at' => '2026-12-08 12:30:00',
        ]);

        $this->assertSame([], $this->starts());
    }

    #[Test]
    public function an_inactive_required_host_closes_the_type(): void
    {
        $this->b->update(['active' => false]);

        $this->assertSame([], $this->starts());
    }

    #[Test]
    public function the_booking_seats_every_host_and_tells_each_of_them(): void
    {
        $result = $this->book('11:00');

        $booking = $result['booking'];
        $this->assertEqualsCanonicalizing([$this->a->id, $this->b->id], $booking->hosts()->get()->modelKeys());
        Mail::assertQueued(HostNotificationMail::class, fn ($mail) => $mail->hasTo('a@example.com'));
        Mail::assertQueued(HostNotificationMail::class, fn ($mail) => $mail->hasTo('b@example.com'));

        // Taken for both hosts, and the same start cannot be booked twice.
        $this->assertSame(['12:00'], $this->starts());
        $this->expectException(SlotTakenException::class);
        $this->book('11:00', 'other@example.com');
    }

    #[Test]
    public function rescheduling_seats_the_current_circle_of_hosts_again(): void
    {
        $booking = $this->book('11:00')['booking'];

        $result = app(BookingService::class)->reschedule($booking, CarbonImmutable::parse('2026-12-08T12:00:00Z'));

        $this->assertEqualsCanonicalizing([$this->a->id, $this->b->id], $result['booking']->hosts()->get()->modelKeys());
        $this->assertSame(['11:00'], $this->starts());
    }

    #[Test]
    public function a_late_payment_conflicts_when_another_participant_was_taken_meanwhile(): void
    {
        $booking = $this->book('11:00')['booking'];
        $booking->update(['status' => Booking::STATUS_CANCELLED, 'meta' => ['reason' => 'hold_expired']]);
        // Only host B gets something else in the same hour while the first hold is gone.
        Block::query()->create(['host_id' => $this->b->id, 'starts_at' => '2026-12-08 11:00:00', 'ends_at' => '2026-12-08 12:00:00']);

        $this->assertTrue(app(SlotFinder::class)->overlapsBooking($booking->fresh(), $this->type, CarbonImmutable::now()));
    }

    #[Test]
    public function slots_at_the_edge_of_the_day_survive_hosts_in_far_away_zones(): void
    {
        // Organiser Berlin works 00:00 to 02:00 on Wednesday; Sydney (UTC+11) works Wednesday 10:00 to 13:00 = Tuesday 23:00 to 02:00 UTC.
        Schedule::forHost($this->a)->update(['timezone' => 'Europe/Berlin', 'weekly' => ['wed' => [['00:00', '02:00']]]]);
        Schedule::forHost($this->b)->update(['timezone' => 'Australia/Sydney', 'weekly' => ['wed' => [['10:00', '13:00']]]]);

        $day = CarbonImmutable::parse('2026-12-09');
        $starts = array_map(
            fn ($slot) => $slot['start']->utc()->format('Y-m-d H:i'),
            app(SlotFinder::class)->slots($this->type->fresh(), $day, $day, CarbonImmutable::now()),
        );

        // Berlin Wed 00:00 to 02:00 is Tue 23:00 to Wed 01:00 UTC; with Sydney Tue 23:00 to Wed 02:00 UTC an hour fits at 23:00 and at 00:00.
        $this->assertSame(['2026-12-08 23:00', '2026-12-09 00:00'], $starts);
    }

    #[Test]
    public function a_booking_of_one_host_alone_blocks_the_collective_slot(): void
    {
        $single = EventType::create([
            'handle' => 'solo', 'title' => 'Solo', 'duration_minutes' => 60, 'slot_interval_minutes' => 60,
            'host_id' => $this->b->id, 'location_value' => 'https://meeting.example.com',
        ]);
        app(BookingService::class)->book($single, CarbonImmutable::parse('2026-12-08T12:00:00Z'), ['name' => 'X', 'email' => 'x@example.com']);

        $this->assertSame(['11:00'], $this->starts());
    }

    #[Test]
    public function a_collective_booking_blocks_the_second_hosts_own_types(): void
    {
        $this->book('12:00');

        $solo = EventType::create([
            'handle' => 'solo-b', 'title' => 'Solo B', 'duration_minutes' => 60, 'slot_interval_minutes' => 60,
            'host_id' => $this->b->id, 'location_value' => 'https://meeting.example.com',
        ]);
        $starts = array_map(fn ($slot) => $slot['start']->format('H:i'), app(SlotFinder::class)->slots(
            $solo, CarbonImmutable::parse('2026-12-08'), CarbonImmutable::parse('2026-12-08'), CarbonImmutable::now(),
        ));

        $this->assertSame(['11:00', '13:00', '14:00'], $starts);
    }

    #[Test]
    public function an_optional_host_joins_when_free_and_stays_out_when_busy(): void
    {
        $c = Host::query()->create(['name' => 'Cem', 'email' => 'c@example.com']);
        Schedule::forHost($c)->update(['timezone' => 'UTC', 'weekly' => ['tue' => [['11:00', '12:00']]]]);
        $this->type->hosts()->attach($c->id, ['required' => false]);

        // Offered at 12:00 although Cem is not there; he joins at 11:00 only.
        $this->assertSame(['11:00', '12:00'], $this->starts());
        $first = $this->book('11:00')['booking'];
        $second = $this->book('12:00', 'two@example.com')['booking'];

        $this->assertContains($c->id, $first->hosts()->get()->modelKeys());
        $this->assertNotContains($c->id, $second->hosts()->get()->modelKeys());
    }

    #[Test]
    public function the_intersection_holds_across_a_daylight_saving_change(): void
    {
        // 2027-03-28: Berlin changes to summer time at 02:00; New York changed two weeks earlier.
        $this->travelTo(CarbonImmutable::parse('2027-03-22T08:00:00Z'));
        Schedule::forHost($this->a)->update(['timezone' => 'Europe/Berlin', 'weekly' => ['mon' => [['15:00', '19:00']]]]);
        Schedule::forHost($this->b)->update(['timezone' => 'America/New_York', 'weekly' => ['mon' => [['09:00', '12:00']]]]);

        $day = CarbonImmutable::parse('2027-03-29');
        $starts = array_map(
            fn ($slot) => $slot['start']->utc()->format('H:i'),
            app(SlotFinder::class)->slots($this->type->fresh(), $day, $day, CarbonImmutable::now()),
        );

        // Berlin (UTC+2) 15 to 19 is 13:00 to 17:00 UTC; New York (UTC-4) 09 to 12 is 13:00 to 16:00 UTC; hour starts up to 15:00 UTC.
        $this->assertSame(['13:00', '14:00', '15:00'], $starts);
    }

    #[Test]
    public function one_participant_cancelling_cancels_the_booking_for_all_and_mails_the_guest(): void
    {
        $booking = $this->book('11:00')['booking'];

        app(BookingService::class)->cancel($booking);

        $this->assertSame(Booking::STATUS_CANCELLED, $booking->fresh()->status);
        $this->assertSame(['11:00', '12:00'], $this->starts());
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->hasTo('guest@example.com'));
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->hasTo('b@example.com'));
    }

    /** @return list<string> */
    private function starts(): array
    {
        $day = CarbonImmutable::parse('2026-12-08');

        return array_map(
            fn ($slot) => $slot['start']->format('H:i'),
            app(SlotFinder::class)->slots($this->type->fresh(), $day, $day, CarbonImmutable::now()),
        );
    }

    /** @return array{booking: Booking, token: string} */
    private function book(string $time, string $email = 'guest@example.com'): array
    {
        return app(BookingService::class)->book(
            $this->type->fresh(), CarbonImmutable::parse('2026-12-08T'.$time.':00Z'), ['name' => 'Gast', 'email' => $email],
        );
    }
}
