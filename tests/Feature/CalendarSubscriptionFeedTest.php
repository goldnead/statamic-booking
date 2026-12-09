<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Ics;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Sabre\VObject\Reader;
use Statamic\Facades\User;

class CalendarSubscriptionFeedTest extends TestCase
{
    public function test_unconfigured_and_wrong_tokens_return_the_same_404(): void
    {
        $url = route('statamic-booking.feed', str_repeat('a', 40));
        $unconfigured = $this->get($url)->assertNotFound();

        Schedule::current()->ensureFeedToken();
        $this->get($url)->assertNotFound()->assertContent($unconfigured->getContent());
    }

    public function test_calendar_exports_recent_and_future_bookings_without_private_details(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09T15:00:00Z'));
        config(['app.url' => 'https://booking.example.test', 'app.locale' => 'en', 'statamic-booking.endpoints.consultation.label' => 'Consultation']);

        $type = EventType::create(['handle' => 'intro', 'title' => 'Introduction', 'duration_minutes' => 30, 'location_type' => 'physical', 'location_value' => 'Room 2']);
        $name = 'Example, Jane;'."\n\x01".str_repeat('😀', 23);
        $requested = $this->booking('request', [
            'endpoint' => 'native:intro',
            'event_type_id' => $type->id,
            'name' => $name,
            'email' => 'jane@example.test',
            'meta' => ['answers' => ['topic' => 'private answer', 'phone' => '555-private']],
            'status' => Booking::STATUS_REQUESTED,
            'scheduled_at' => '2026-11-10T00:00:00Z',
        ]);
        $this->booking('held', ['status' => Booking::STATUS_HELD, 'hold_expires_at' => now()->addHours(3), 'meeting_url' => 'https://meeting.example.test']);
        $this->booking('lapsed-hold', ['status' => Booking::STATUS_HELD, 'hold_expires_at' => now()->subMinute()]);
        $this->booking('rescheduled', ['status' => Booking::STATUS_RESCHEDULED, 'endpoint' => 'other', 'duration_minutes' => null]);
        $this->booking('confirmed');
        $this->booking('dated-cancellation', ['cancelled_at' => now()]);
        $this->booking('too-old', ['scheduled_at' => '2026-11-08T23:59:59Z']);
        foreach (['cancelled', 'rejected', 'expired'] as $status) {
            $this->booking($status, ['status' => $status]);
        }

        $url = route('statamic-booking.feed', Schedule::current()->ensureFeedToken());
        $response = $this->get($url)->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->assertHeader('Cache-Control', 'max-age=300, private')
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $body = $response->getContent();
        $this->travel(1)->hours();
        $this->get($url)->assertOk()->assertContent($body);

        foreach (['jane@example.test', 'private answer', '555-private', 'ATTENDEE', 'ORGANIZER', "\x01"] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
        foreach (explode("\r\n", $body) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
        $this->assertStringContainsString('SUMMARY:Introduction with Example\\, Jane\\;', $body);

        $calendar = Reader::read($body);
        $this->assertSame('PUBLISH', (string) $calendar->METHOD);
        $this->assertSame('Bookings', (string) $calendar->{'X-WR-CALNAME'});
        $this->assertSame('PT1H', (string) $calendar->{'REFRESH-INTERVAL'});
        $this->assertSame('PT1H', (string) $calendar->{'X-PUBLISHED-TTL'});
        $events = iterator_to_array($calendar->VEVENT);
        $this->assertSame(
            array_map(fn ($id) => $id.'@booking.example.test', ['request', 'held', 'rescheduled', 'confirmed']),
            array_map(fn ($event) => (string) $event->UID, $events),
        );
        $this->assertSame((string) Reader::read(Ics::render($requested, $type, null))->VEVENT->UID, (string) $events[0]->UID);
        $this->assertSame('Introduction with Example, Jane;'.str_repeat('😀', 23).' (Request)', (string) $events[0]->SUMMARY);
        $this->assertSame('20261209T150000Z', (string) $events[0]->DTSTAMP);
        $this->assertSame('0', (string) $events[0]->SEQUENCE);
        $this->assertSame('', (string) $events[0]->DESCRIPTION);
        $this->assertSame('Room 2', (string) $events[0]->LOCATION);
        $this->assertSame('https://meeting.example.test', (string) $events[1]->LOCATION);
        $this->assertSame('Consultation with Guest (reserved)', (string) $events[1]->SUMMARY);
        $this->assertSame('Appointment with Guest', (string) $events[2]->SUMMARY);
        $this->assertFalse(isset($events[2]->DTEND));
        $this->assertSame(['TENTATIVE', 'TENTATIVE', 'CONFIRMED', 'CONFIRMED'], array_map(fn ($event) => (string) $event->STATUS, $events));
    }

    public function test_only_authorized_users_can_replace_the_encrypted_token(): void
    {
        $schedule = Schedule::current();
        $regenerateUrl = cp_route('booking.feed.regenerate');
        $user = tap(User::make()->email('guest@example.test'))->save();
        $this->actingAs($user)->postJson($regenerateUrl)->assertForbidden();
        $this->assertNull(Schedule::current()->feed_token);

        $user->makeSuper()->save();
        $availability = $this->actingAs($user)->getJson(cp_route('booking.availability'))->assertOk();
        $old = Schedule::current()->feed_token;
        $oldUrl = route('statamic-booking.feed', $old);
        $availability->assertJsonPath('blueprint.tabs.0.sections.2.fields.0.component', 'calendar_subscription')
            ->assertJsonPath('blueprint.tabs.0.sections.2.fields.0.url', $oldUrl);
        $this->assertSame($old, Schedule::current()->ensureFeedToken());
        $this->assertStringNotContainsString($old, DB::table($schedule->getTable())->where('id', $schedule->id)->value('feed_token'));

        $newUrl = $this->postJson($regenerateUrl)->assertOk()->json('url');
        $this->get($oldUrl)->assertNotFound();
        $this->get($newUrl)->assertOk();

        // From the CP page (Inertia) the answer is a redirect back, not JSON.
        $this->from(cp_route('booking.availability'))->post($regenerateUrl)->assertRedirect(cp_route('booking.availability'));
        $this->get($newUrl)->assertNotFound();
    }

    public function test_an_undecryptable_token_is_replaced_instead_of_breaking_the_screen_and_the_feed(): void
    {
        $schedule = Schedule::current();
        DB::table($schedule->getTable())->where('id', 1)->update(['feed_token' => 'not-an-encrypted-payload']);

        $this->get(route('statamic-booking.feed', str_repeat('a', 40)))->assertNotFound();

        $token = Schedule::current()->ensureFeedToken();
        $this->assertSame(40, strlen($token));
        $this->get(route('statamic-booking.feed', $token))->assertOk();
    }

    public function test_the_feed_keeps_only_the_first_2000_events_in_start_order(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09T15:00:00Z'));
        $this->booking('last', ['scheduled_at' => '2027-01-03T00:00:00Z']);

        foreach (array_chunk(range(1, 2000), 200) as $ids) {
            Booking::query()->insert(array_map(fn ($id) => [
                'external_id' => 'event-'.$id,
                'endpoint' => 'consultation',
                'scheduled_at' => '2027-01-02 10:00:00',
            ], $ids));
        }

        $this->booking('first', ['scheduled_at' => '2026-11-09T00:00:00Z']);
        $url = route('statamic-booking.feed', Schedule::current()->ensureFeedToken());
        $events = iterator_to_array(Reader::read($this->get($url)->assertOk()->getContent())->VEVENT);

        $this->assertCount(2000, $events);
        $this->assertStringStartsWith('first@', (string) $events[0]->UID);
        $this->assertStringStartsWith('event-1999@', (string) $events[1999]->UID);
    }

    private function booking(string $id, array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'external_id' => $id,
            'endpoint' => 'consultation',
            'name' => 'Guest',
            'scheduled_at' => '2027-01-02T10:00:00Z',
            'duration_minutes' => 30,
        ]);
    }
}
