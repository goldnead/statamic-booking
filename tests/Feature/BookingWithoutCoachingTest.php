<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\Coaching\Contracts\SessionCommands;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[PreserveGlobalState(false)]
class BookingWithoutCoachingTest extends TestCase
{
    #[RunInSeparateProcess]
    public function test_booking_behaves_as_before_without_coaching(): void
    {
        if (interface_exists(SessionCommands::class)) {
            $this->markTestSkipped('Coaching is installed.');
        }

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        Schedule::current()->update(['weekly' => ['tue' => [['09:00', '17:00']]]]);
        Mail::fake();
        EventType::create([
            'handle' => 'coaching',
            'title' => 'Coaching',
            'duration_minutes' => 30,
            'coaching_mode' => 'credit',
        ]);

        $url = $this->postJson('/!/statamic-booking/native/coaching/book', [
            'start' => '2026-12-08T10:00:00Z',
            'email' => 'student@example.com',
            'name' => 'Student',
        ])->assertOk()->json('manage_url');
        $this->assertArrayNotHasKey('coaching', Booking::firstOrFail()->meta);
        $this->travelTo(CarbonImmutable::parse('2026-12-08T09:00:00Z'));
        $this->postJson($url.'/cancel')->assertConflict();
    }
}
