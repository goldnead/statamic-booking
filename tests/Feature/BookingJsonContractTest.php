<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\CoachingCreditCheckFailedException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Mail;

class BookingJsonContractTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native/intro/';

    private const GUEST = [
        'start' => '2026-12-07T23:00:00Z',
        'name' => 'Maria',
        'email' => 'maria@example.com',
        'timezone' => 'America/New_York',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        Schedule::current()->update(['weekly' => ['tue' => [['00:00', '01:00']]]]);
        EventType::create([
            'handle' => 'intro',
            'title' => 'Introduction',
            'duration_minutes' => 30,
            'max_days_ahead' => 2,
        ]);
    }

    public function test_slots_and_days_return_utc_starts_and_schedule_dates(): void
    {
        $this->getJson(self::PREFIX.'slots?from=2026-12-08&to=2026-12-08')->assertOk()->assertExactJson([
            'timezone' => 'Europe/Berlin',
            'duration' => 30,
            'slots' => [['start' => self::GUEST['start']], ['start' => '2026-12-07T23:30:00Z']],
            'unavailable' => false,
        ]);
        $this->getJson(self::PREFIX.'days?month=2026-12')->assertOk()->assertExactJson([
            'timezone' => 'Europe/Berlin',
            'month' => '2026-12',
            'days' => ['2026-12-08' => 2],
            'unavailable' => false,
        ]);

        $this->getJson(self::PREFIX.'days?month=2027-01')->assertOk()
            ->assertJsonPath('unavailable', false)->assertSee('"days":{}', false);
        $this->getJson(self::PREFIX.'slots?from=2026-12-08&to=2027-02-01')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->get(self::PREFIX.'days?month[]=2026-12')->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->getJson(self::PREFIX.'days?month=2026-13')->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->getJson('/!/statamic-booking/native/unknown/days?month=2026-12')->assertNotFound();
    }

    public function test_days_and_slots_report_a_blocking_feed_and_share_the_throttle(): void
    {
        Feed::create(['label' => 'Personal calendar', 'url' => 'https://calendar.example/private.ics']);
        config(['statamic-booking.rate_limit' => 2]);

        $this->getJson(self::PREFIX.'days?month=2026-12')->assertOk()
            ->assertJsonPath('unavailable', true)->assertSee('"days":{}', false);
        $this->getJson(self::PREFIX.'slots?from=2026-12-08&to=2026-12-08')->assertOk()
            ->assertJsonPath('unavailable', true)->assertJsonPath('slots', []);
        $this->getJson(self::PREFIX.'days?month=2026-12')->assertTooManyRequests()->assertJsonStructure(['message']);
    }

    public function test_booking_success_honeypot_conflict_and_validation_responses(): void
    {
        Mail::fake();
        $this->postJson(self::PREFIX.'book', self::GUEST + ['website' => 'filled'])
            ->assertOk()->assertExactJson(['status' => 'booked', 'manage_url' => null]);
        $this->assertSame(0, Booking::count());

        $response = $this->postJson(self::PREFIX.'book', self::GUEST)->assertOk();
        $response->assertExactJson(['status' => 'booked', 'manage_url' => $response->json('manage_url')]);
        $this->assertMatchesRegularExpression('~/manage/[A-Za-z0-9]{40}$~', $response->json('manage_url'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->postJson(self::PREFIX.'book', self::GUEST)->assertConflict()
            ->assertExactJson(['message' => __('statamic-booking::native.slot_taken')]);
        $this->postJson(self::PREFIX.'book', [])->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors' => ['start']])->assertJsonValidationErrors('start');
    }

    public function test_checkout_response_contains_the_redirect_instead_of_a_manage_link(): void
    {
        $this->mock(BookingService::class)->shouldReceive('book')->once()
            ->andReturn(['checkout_url' => 'https://checkout.example/session']);

        $this->postJson(self::PREFIX.'book', self::GUEST)->assertOk()
            ->assertExactJson(['status' => 'held', 'checkout_url' => 'https://checkout.example/session']);
    }

    public function test_coaching_service_failure_has_a_message_and_returns_503(): void
    {
        $this->mock(BookingService::class)->shouldReceive('book')->once()
            ->andThrow(CoachingCreditCheckFailedException::class);

        $this->postJson(self::PREFIX.'book', self::GUEST)->assertServiceUnavailable()
            ->assertExactJson(['message' => __('statamic-booking::native.booking_unavailable')]);
    }
}
