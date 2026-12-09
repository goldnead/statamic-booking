<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GroupSession;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;

/**
 * W2-3: a group appointment is one session with several guests, one seat per booking.
 */
class GroupSessionTest extends TestCase
{
    private EventType $group;

    private BookingService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'host@example.com', 'app.url' => 'http://localhost']);
        Mail::fake();
        Schedule::current()->update(['timezone' => 'UTC', 'weekly' => ['tue' => [['09:00', '13:00']]]]);
        $this->group = EventType::create([
            'handle' => 'chorprobe', 'title' => 'Chorprobe', 'kind' => EventType::KIND_GROUP, 'capacity' => 3,
            'duration_minutes' => 60, 'slot_interval_minutes' => 60, 'location_value' => 'https://meeting.example.com',
        ]);
        $this->service = app(BookingService::class);
    }

    #[Test]
    public function the_first_guest_opens_the_session_and_the_slot_shows_the_seats_that_are_left(): void
    {
        $this->assertSame([3, 3, 3, 3], array_column($this->slots(), 'seats_left'));

        $this->book('a@example.com');

        $session = GroupSession::query()->sole();
        $this->assertSame(3, $session->capacity);
        $this->assertSame(CarbonImmutable::parse('2026-12-08T10:00:00Z')->getTimestamp(), $session->starts_at->getTimestamp());
        $this->assertSame($session->id, Booking::query()->sole()->session_id);

        $slots = $this->slots();
        $this->assertSame(['09:00', '10:00', '11:00', '12:00'], array_map(fn ($slot) => $slot['start']->format('H:i'), $slots));
        $this->assertSame([3, 2, 3, 3], array_column($slots, 'seats_left'));
        $this->assertSame(3, $slots[1]['capacity']);
    }

    #[Test]
    public function the_last_seat_is_taken_once_and_the_slot_is_gone_when_the_session_is_full(): void
    {
        $this->book('a@example.com');
        $this->book('b@example.com');
        $this->book('c@example.com');

        $this->assertSame(1, GroupSession::query()->count());
        $this->assertSame(3, Booking::query()->where('session_id', GroupSession::query()->value('id'))->count());
        $this->assertSame(['09:00', '11:00', '12:00'], array_map(fn ($slot) => $slot['start']->format('H:i'), $this->slots()));

        $this->expectException(SlotTakenException::class);
        $this->book('d@example.com');
    }

    #[Test]
    public function a_cancelling_guest_gives_the_seat_back_and_the_session_stays(): void
    {
        $this->book('a@example.com');
        $second = $this->book('b@example.com');
        $this->book('c@example.com');

        $this->service->cancel($second['booking'], CarbonImmutable::parse('2026-12-07T08:00:00Z'));

        $this->assertSame(1, $this->slots()[1]['seats_left']);
        $this->book('d@example.com');
        $this->assertSame(1, GroupSession::query()->count());
    }

    #[Test]
    public function the_host_cancelling_a_session_cancels_every_guest_and_mails_each_of_them(): void
    {
        Event::fake([BookingCancelled::class]);
        $this->book('a@example.com');
        $this->book('b@example.com');
        $session = GroupSession::query()->sole();

        $this->service->cancelSession($session);

        $this->assertSame(GroupSession::STATUS_CANCELLED, $session->fresh()->status);
        $this->assertSame(0, Booking::query()->where('status', Booking::STATUS_BOOKED)->count());
        $this->assertSame(2, Booking::query()->where('status', Booking::STATUS_CANCELLED)->count());
        Event::assertDispatchedTimes(BookingCancelled::class, 2);
        Mail::assertQueued(BookingCancelledMail::class, fn (BookingCancelledMail $mail) => $mail->hasTo('a@example.com'));
        Mail::assertQueued(BookingCancelledMail::class, fn (BookingCancelledMail $mail) => $mail->hasTo('b@example.com'));

        // The slot is open again with all seats, on the same (reopened) session row.
        $this->assertSame(3, $this->slots()[1]['seats_left']);
        $this->book('c@example.com');
        $this->assertSame(1, GroupSession::query()->count());
        $this->assertSame(GroupSession::STATUS_OPEN, $session->fresh()->status);
    }

    #[Test]
    public function a_session_blocks_the_host_for_other_types_and_overlapping_starts(): void
    {
        $single = EventType::create(['handle' => 'einzel', 'title' => 'Einzel', 'duration_minutes' => 60, 'slot_interval_minutes' => 60]);
        $this->book('a@example.com');
        $day = CarbonImmutable::parse('2026-12-08');

        $singleStarts = array_map(fn ($slot) => $slot['start']->format('H:i'), (new SlotFinder)->slots($single, $day, $day, CarbonImmutable::parse('2026-12-07T08:00:00Z')));
        $this->assertSame(['09:00', '11:00', '12:00'], $singleStarts);

        // A group type with a finer grid: the session at 10:00 blocks 10:30 (another session), not 10:00 itself.
        $this->group->update(['slot_interval_minutes' => 30]);
        $starts = array_map(fn ($slot) => $slot['start']->format('H:i'), $this->slots());
        $this->assertContains('10:00', $starts);
        $this->assertNotContains('10:30', $starts);
        $this->assertNotContains('09:30', $starts);
    }

    #[Test]
    public function the_daily_limit_counts_sessions_not_guests(): void
    {
        $this->group->update(['daily_limit' => 1]);

        $this->book('a@example.com');
        $this->book('b@example.com');

        // One session today: the day is used up for every other start, but the open session still takes guests.
        $this->assertSame(['10:00'], array_map(fn ($slot) => $slot['start']->format('H:i'), $this->slots()));
        $this->book('c@example.com');
    }

    #[Test]
    public function a_held_seat_counts_until_the_hold_runs_out(): void
    {
        $this->book('a@example.com');
        $session = GroupSession::query()->sole();
        foreach (['b@example.com' => '2026-12-07T08:10:00Z', 'c@example.com' => '2026-12-07T07:00:00Z'] as $email => $expires) {
            Booking::query()->create([
                'endpoint' => 'native:chorprobe', 'external_id' => uniqid('h-'), 'status' => Booking::STATUS_HELD,
                'event_type_id' => $this->group->id, 'host_id' => $this->group->resolveHost()->id, 'session_id' => $session->id,
                'scheduled_at' => $session->starts_at, 'duration_minutes' => 60, 'hold_expires_at' => $expires, 'email' => $email, 'name' => 'Gast',
            ]);
        }

        // a (booked) and b (held, still valid) take seats, c's hold has lapsed.
        $this->assertSame(1, $this->slots()[1]['seats_left']);
    }

    #[Test]
    public function rescheduling_moves_the_guest_into_another_session(): void
    {
        $first = $this->book('a@example.com');
        $this->book('b@example.com');

        $this->service->reschedule($first['booking'], CarbonImmutable::parse('2026-12-08T11:00:00Z'), CarbonImmutable::parse('2026-12-07T08:00:00Z'));

        $this->assertSame(2, GroupSession::query()->count());
        $this->assertSame([3, 2, 2, 3], array_column($this->slots(), 'seats_left'));
    }

    #[Test]
    public function the_database_refuses_a_second_session_row_for_the_same_start(): void
    {
        $this->book('a@example.com');
        $existing = GroupSession::query()->sole();

        $this->expectException(QueryException::class);
        GroupSession::query()->create([
            'event_type_id' => $existing->event_type_id, 'host_id' => $existing->host_id,
            'starts_at' => $existing->starts_at, 'capacity' => 3,
        ]);
    }

    #[Test]
    public function a_group_type_cannot_be_bound_to_coaching(): void
    {
        $this->group->update(['coaching_session_type_id' => 5]);

        $this->expectException(LogicException::class);
        $this->book('a@example.com');
    }

    #[Test]
    public function the_capacity_of_a_session_does_not_change_when_the_type_does(): void
    {
        $this->book('a@example.com');
        $this->group->update(['capacity' => 10]);

        $this->assertSame(3, GroupSession::query()->sole()->capacity);
        $this->assertSame(2, $this->slots()[1]['seats_left']);
    }

    #[Test]
    public function a_late_payment_into_a_session_that_filled_up_meanwhile_is_flagged_as_a_conflict(): void
    {
        $this->group->update(['capacity' => 2]);
        $first = $this->book('a@example.com');
        $session = GroupSession::query()->sole();
        $first['booking']->update(['status' => Booking::STATUS_HELD, 'hold_expires_at' => '2026-12-07T07:00:00Z']);
        $this->book('b@example.com');
        $this->book('c@example.com');
        $this->assertSame(2, $session->bookings()->occupying(CarbonImmutable::now())->count());

        $this->service->paymentPaid($first['booking']->external_id, 'pay-1');

        $paid = $first['booking']->fresh();
        $this->assertSame(Booking::STATUS_BOOKED, $paid->status);
        $this->assertTrue($paid->meta['conflict']);
    }

    #[Test]
    public function a_late_payment_into_a_cancelled_session_is_flagged_as_a_conflict(): void
    {
        $first = $this->book('a@example.com');
        $session = GroupSession::query()->sole();
        $first['booking']->update(['status' => Booking::STATUS_HELD, 'hold_expires_at' => '2026-12-07T07:00:00Z']);
        $session->update(['status' => GroupSession::STATUS_CANCELLED]);

        $this->service->paymentPaid($first['booking']->external_id, 'pay-1');

        $this->assertTrue($first['booking']->fresh()->meta['conflict']);
    }

    #[Test]
    public function cancelling_a_session_counts_the_guests_and_leaves_a_guest_who_cancelled_alone(): void
    {
        Event::fake([BookingCancelled::class]);
        $a = $this->book('a@example.com');
        $this->book('b@example.com');
        $this->service->cancel($a['booking'], CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
        $session = GroupSession::query()->sole();

        $this->assertSame(1, $this->service->cancelSession($session));
        $this->assertSame(0, $this->service->cancelSession($session));

        // One cancellation by the guest, one by the host, no third one.
        Event::assertDispatchedTimes(BookingCancelled::class, 2);
        Mail::assertQueued(BookingCancelledMail::class, fn (BookingCancelledMail $mail) => $mail->hasTo('b@example.com'));
    }

    #[Test]
    public function the_same_address_cannot_take_two_seats_of_one_session(): void
    {
        $this->book('a@example.com');

        try {
            $this->book('A@Example.com');
            $this->fail('A second seat for the same address was given.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('email', $e->errors());
        }

        $this->assertSame(1, Booking::query()->count());
        // Another session is another matter.
        $this->book('a@example.com', '2026-12-08T11:00:00Z');
        $this->assertSame(2, Booking::query()->count());
    }

    #[Test]
    public function a_rescheduled_guest_leaves_the_old_session_and_sits_in_the_new_one(): void
    {
        $first = $this->book('a@example.com');
        $old = $first['booking']->session_id;

        $moved = $this->service->reschedule($first['booking'], CarbonImmutable::parse('2026-12-08T11:00:00Z'), CarbonImmutable::parse('2026-12-07T08:00:00Z'));

        $this->assertSame(Booking::STATUS_CANCELLED, $first['booking']->fresh()->status);
        $this->assertNotSame($old, $moved['booking']->session_id);
        $this->assertSame(CarbonImmutable::parse('2026-12-08T11:00:00Z')->getTimestamp(), GroupSession::query()->findOrFail($moved['booking']->session_id)->starts_at->getTimestamp());
    }

    #[Test]
    public function the_slots_endpoint_tells_the_guest_how_many_seats_are_left(): void
    {
        $this->book('a@example.com');
        $single = EventType::create(['handle' => 'einzel', 'title' => 'Einzel', 'duration_minutes' => 60]);

        $response = $this->getJson('/!/statamic-booking/native/chorprobe/slots?from=2026-12-08&to=2026-12-08')->assertOk();
        $this->assertSame(
            [['start' => '2026-12-08T09:00:00Z', 'seats_left' => 3, 'capacity' => 3], ['start' => '2026-12-08T10:00:00Z', 'seats_left' => 2, 'capacity' => 3]],
            array_slice($response->json('slots'), 0, 2),
        );

        // A single appointment keeps its shape: no seat keys.
        $this->assertTrue($single->active);
        $this->getJson('/!/statamic-booking/native/einzel/slots?from=2026-12-08&to=2026-12-08')->assertOk()
            ->assertJsonMissingPath('slots.0.seats_left');
    }

    /** @return array{booking: Booking, token: string, checkout_url: string|null} */
    private function book(string $email, string $time = '2026-12-08T10:00:00Z'): array
    {
        return DB::transaction(fn () => $this->service->book($this->group->fresh(), CarbonImmutable::parse($time), ['name' => 'Gast', 'email' => $email, 'timezone' => 'UTC']));
    }

    /** @return list<array{start: CarbonImmutable, end: CarbonImmutable, seats_left?: int, capacity?: int}> */
    private function slots(): array
    {
        $day = CarbonImmutable::parse('2026-12-08');

        return (new SlotFinder)->slots($this->group->fresh(), $day, $day, CarbonImmutable::parse('2026-12-07T08:00:00Z'));
    }
}
