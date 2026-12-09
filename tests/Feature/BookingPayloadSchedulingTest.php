<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GroupSession;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\TypeSnapshot;
use Goldnead\StatamicBooking\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The scheduling part of a native booking's event payload: what kind of
 * appointment it is, which group session it sits in with the seats left, and
 * who hosts it.
 *
 * The keys are appended after the original ones, which keep their order, so
 * the existing consumers of the payload see the same shape plus the new tail.
 */
class BookingPayloadSchedulingTest extends TestCase
{
    /** The keys that were there before the scheduling part was added. */
    protected const ORIGINAL_KEYS = ['type_snapshot', 'answers'];

    /** The keys the scheduling part adds, in the order they are appended. */
    protected const NEW_KEYS = ['kind', 'session_id', 'seats_left', 'capacity', 'hosts'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-09T12:00:00Z'));
    }

    #[Test]
    public function a_single_booking_is_a_single_kind_with_no_session_and_its_one_host(): void
    {
        $host = Host::default();
        $type = $this->type('einzel', EventType::KIND_SINGLE);
        $booking = $this->booking(['event_type_id' => $type->id, 'host_id' => $host->id]);

        $payload = TypeSnapshot::payload($booking);

        $this->assertSame('single', $payload['kind']);
        $this->assertNull($payload['session_id']);
        $this->assertNull($payload['seats_left']);
        $this->assertNull($payload['capacity']);
        $this->assertSame([['id' => $host->id, 'name' => $host->name]], $payload['hosts']);
    }

    #[Test]
    public function a_guest_of_a_group_session_carries_the_session_its_capacity_and_the_seats_left(): void
    {
        $type = $this->type('chorprobe', EventType::KIND_GROUP);
        $host = Host::default();
        $session = GroupSession::create([
            'event_type_id' => $type->id,
            'host_id' => $host->id,
            'starts_at' => '2026-12-15 10:00:00',
            'capacity' => 4,
        ]);

        $guest = $this->booking(['event_type_id' => $type->id, 'host_id' => $host->id, 'session_id' => $session->id, 'email' => 'a@example.com']);
        $this->booking(['event_type_id' => $type->id, 'host_id' => $host->id, 'session_id' => $session->id, 'email' => 'b@example.com']);
        // One held seat with time left, one held seat whose hold has run out.
        $this->booking([
            'event_type_id' => $type->id, 'host_id' => $host->id, 'session_id' => $session->id, 'email' => 'c@example.com',
            'status' => Booking::STATUS_HELD, 'hold_expires_at' => '2026-12-09 12:30:00',
        ]);
        $this->booking([
            'event_type_id' => $type->id, 'host_id' => $host->id, 'session_id' => $session->id, 'email' => 'd@example.com',
            'status' => Booking::STATUS_HELD, 'hold_expires_at' => '2026-12-09 11:00:00',
        ]);

        $payload = TypeSnapshot::payload($guest->fresh());

        $this->assertSame('group', $payload['kind']);
        $this->assertSame($session->id, $payload['session_id']);
        $this->assertSame(4, $payload['capacity']);
        $this->assertSame(1, $payload['seats_left'], 'two booked seats and one live hold are taken; the expired hold is not');
        $this->assertSame([['id' => $host->id, 'name' => $host->name]], $payload['hosts']);
    }

    #[Test]
    public function a_collective_booking_names_every_host_in_it_ordered_by_id(): void
    {
        $organiser = Host::create(['name' => 'Anna Organisation']);
        $second = Host::create(['name' => 'Bert Beteiligt']);
        $type = $this->type('team', EventType::KIND_COLLECTIVE);
        $booking = $this->booking(['event_type_id' => $type->id, 'host_id' => $organiser->id]);
        $booking->hosts()->attach([$second->id, $organiser->id]);

        $payload = TypeSnapshot::payload($booking->fresh());

        $this->assertSame('collective', $payload['kind']);
        $this->assertNull($payload['session_id']);
        $this->assertNull($payload['seats_left']);
        $this->assertNull($payload['capacity']);
        $this->assertSame([
            ['id' => $organiser->id, 'name' => 'Anna Organisation'],
            ['id' => $second->id, 'name' => 'Bert Beteiligt'],
        ], $payload['hosts']);
    }

    #[Test]
    public function a_booking_without_a_type_or_a_host_is_a_single_with_nobody_listed(): void
    {
        // The `creating` hook gives every new row the default host, so a legacy
        // row without one is only reachable by clearing it afterwards.
        $booking = $this->booking(['event_type_id' => null]);
        $booking->update(['host_id' => null]);

        $payload = TypeSnapshot::payload($booking->fresh());

        $this->assertSame('single', $payload['kind']);
        $this->assertSame([], $payload['hosts']);
    }

    #[Test]
    public function the_original_keys_keep_their_order_and_the_new_ones_are_appended(): void
    {
        $booking = $this->booking(['event_type_id' => $this->type('einzel', EventType::KIND_SINGLE)->id]);

        $this->assertSame(
            [...self::ORIGINAL_KEYS, ...self::NEW_KEYS],
            array_keys(TypeSnapshot::payload($booking)),
        );
    }

    /** @param array<string, mixed> $overrides */
    protected function booking(array $overrides = []): Booking
    {
        return Booking::query()->create(array_merge([
            'endpoint' => 'native:beratung',
            'external_id' => 'cal-'.uniqid(),
            'status' => Booking::STATUS_BOOKED,
            'scheduled_at' => '2026-12-15 10:00:00',
            'timezone' => 'Europe/Berlin',
            'duration_minutes' => 60,
            'name' => 'Maria Beispiel',
            'email' => 'maria@example.com',
        ], $overrides));
    }

    protected function type(string $handle, string $kind): EventType
    {
        return EventType::create([
            'handle' => $handle,
            'title' => ucfirst($handle),
            'kind' => $kind,
            'capacity' => $kind === EventType::KIND_GROUP ? 4 : null,
            'duration_minutes' => 60,
            'slot_interval_minutes' => 60,
        ]);
    }
}
