<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Tests\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class WebhookEventFieldsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__.'/../Fakes/booking-integrations.php';

        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->instance('webhook-manager', new class
        {
            public array $triggers = [];

            public function registerEventTrigger(string $event, array $config): void
            {
                $this->triggers[$event] = $config;
            }
        });
    }

    public function test_cancellation_carries_reason_and_who(): void
    {
        $booking = $this->row('abc', ['meta' => ['cancel_reason' => 'krank']]);

        $byGuest = $this->payload(new BookingCancelled($booking, byGuest: true));
        $this->assertSame('krank', $byGuest['cancellation_reason']);
        $this->assertSame('guest', $byGuest['cancelled_by']);

        $byHost = $this->payload(new BookingCancelled($this->row('def')));
        $this->assertNull($byHost['cancellation_reason']);
        $this->assertSame('host', $byHost['cancelled_by']);
    }

    public function test_a_provider_booking_does_not_guess_who_cancelled(): void
    {
        $booking = $this->row('cal-1', ['endpoint' => 'beratung']);

        $this->assertNull($this->payload(new BookingCancelled($booking))['cancelled_by']);
    }

    public function test_reschedule_carries_the_previous_id_and_start(): void
    {
        $this->row('old', ['status' => 'cancelled', 'scheduled_at' => '2026-12-01T09:00:00Z']);
        $new = $this->row('new');

        $payload = $this->payload(new BookingRescheduled($new, [], 'old'));

        $this->assertSame('old', $payload['previous_external_id']);
        $this->assertSame('2026-12-01T09:00:00+00:00', $payload['previous_scheduled_at']);
    }

    public function test_conference_id_only_for_zoom(): void
    {
        $zoom = $this->row('z', ['type_snapshot' => ['conference_provider' => 'zoom'], 'meta' => ['conference' => ['id' => 123456]]]);
        $meet = $this->row('m', ['type_snapshot' => ['conference_provider' => 'google_meet'], 'meta' => ['conference' => ['id' => 'evt']]]);

        $this->assertSame('123456', $this->payload(new BookingMade($zoom))['conference_id']);
        $this->assertNull($this->payload(new BookingMade($meet))['conference_id']);
        $this->assertNull($this->payload(new BookingMade($zoom))['cancelled_by']);
    }

    /** @return array<string, mixed> */
    private function payload(object $event): array
    {
        return app('webhook-manager')->triggers[$event::class]['payload']($event);
    }

    /** @param array<string, mixed> $with */
    private function row(string $id, array $with = []): Booking
    {
        $type = EventType::firstOrCreate(['handle' => 'consultation'], ['title' => 'Consultation', 'duration_minutes' => 30]);

        return Booking::create($with + [
            'event_type_id' => $type->id,
            'external_id' => $id,
            'endpoint' => 'native:consultation',
            'status' => 'booked',
            'name' => 'Maria',
            'email' => 'guest@example.com',
            'scheduled_at' => '2026-12-10T13:30:00Z',
            'duration_minutes' => 30,
            'timezone' => 'Europe/Berlin',
        ]);
    }
}
