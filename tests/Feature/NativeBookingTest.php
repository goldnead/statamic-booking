<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRequested;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\CancelNotAllowedException;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Sabre\VObject\Reader;

class NativeBookingTest extends TestCase
{
    private EventType $type;

    private BookingService $service;

    private const PREFIX = '/!/statamic-booking/native/';

    private const GUEST = ['name' => 'Maria', 'email' => 'maria@example.com', 'timezone' => 'America/New_York'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'host@example.com', 'app.url' => 'http://localhost']);
        Schedule::current()->update(['weekly' => [
            'mon' => [['09:00', '17:00']],
            'tue' => [['09:00', '17:00']],
            'wed' => [['09:00', '17:00']],
        ]]);
        $this->type = EventType::create([
            'handle' => 'beratung',
            'title' => 'Erstgespräch',
            'description' => 'Ein Kennenlernen',
            'duration_minutes' => 30,
            'min_notice_minutes' => 60,
            'slot_interval_minutes' => 15,
            'location_value' => 'https://meeting.example.com',
        ]);
        $this->service = app(BookingService::class);
    }

    private function start(string $time = '2026-12-08T10:00:00Z'): CarbonImmutable
    {
        return CarbonImmutable::parse($time);
    }

    public function test_booking_persists_details_and_queues_mail_after_commit(): void
    {
        Mail::fake();
        Event::fake([BookingMade::class]);
        $this->type->update(['questions' => [
            ['handle' => 'topic', 'label' => 'Topic', 'type' => 'text', 'required' => true],
        ]]);

        DB::beginTransaction();
        $result = $this->service->book($this->type, $this->start(), self::GUEST + [
            'answers' => ['topic' => 'Test', 'ignored' => 'value'],
        ]);
        Event::assertNotDispatched(BookingMade::class);
        Mail::assertNothingQueued();
        DB::commit();

        ['booking' => $booking, 'token' => $token] = $result;
        $this->assertSame('native:beratung', $booking->endpoint);
        $this->assertTrue(Str::isUuid($booking->external_id));
        $this->assertSame($this->type->id, $booking->event_type_id);
        $this->assertSame('booked', $booking->status);
        $this->assertSame($this->start()->getTimestamp(), $booking->scheduled_at->getTimestamp());
        $this->assertSame(30, $booking->duration_minutes);
        $this->assertSame('Maria', $booking->name);
        $this->assertSame('maria@example.com', $booking->email);
        $this->assertSame('America/New_York', $booking->timezone);
        $this->assertSame('https://meeting.example.com', $booking->meeting_url);
        $this->assertSame(['answers' => ['topic' => 'Test'], 'source' => 'native'], $booking->meta);
        $this->assertSame(40, strlen($token));
        $this->assertSame(hash('sha256', $token), $booking->token_hash);
        $this->assertTrue($booking->is($this->service->findByToken($token)));
        Event::assertDispatched(BookingMade::class, fn ($event) => $event->booking->is($booking)
            && $event->payload['answers'] === [['handle' => 'topic', 'label' => 'Topic', 'value' => 'Test']]);
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->hasTo($booking->email)
            && $mail->manageUrl === route('statamic-booking.native.manage', $token));
        Mail::assertQueued(HostNotificationMail::class, fn ($mail) => $mail->hasTo('host@example.com'));
    }

    public function test_native_booking_stores_utc_and_displays_guest_time_with_a_berlin_app_timezone(): void
    {
        config(['app.timezone' => 'Europe/Berlin', 'mail.default' => 'array', 'queue.default' => 'sync']);
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');

        try {
            $response = $this->postJson(self::PREFIX.'beratung/book', self::GUEST + [
                'start' => '2026-12-08T10:00:00Z',
            ])->assertOk();
            $this->get($response->json('manage_url'))->assertOk()->assertSee('Tuesday, December 8, 2026, 5:00 AM (America/New_York)');
            $this->postJson(self::PREFIX.'beratung/book', self::GUEST + [
                'start' => '2026-12-08T10:00:00Z',
            ])->assertConflict();

            $message = Mail::mailer()->getSymfonyTransport()->messages()[0]->getOriginalMessage();
            $calendar = $message->getAttachments()[0]->getBody();
            $this->assertStringContainsString("DTSTART;TZID=America/New_York:20261208T050000\r\n", $calendar);
            $this->assertStringContainsString("DTEND;TZID=America/New_York:20261208T053000\r\n", $calendar);
            $this->assertSame('2026-12-08 10:00:00', Reader::read($calendar)->VEVENT->DTSTART->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-08 10:00:00', Booking::firstOrFail()->getRawOriginal('scheduled_at'));
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function test_request_can_be_confirmed_or_rejected_only_once(): void
    {
        Mail::fake();
        Event::fake([BookingRequested::class, BookingMade::class, BookingCancelled::class]);
        $this->type->update(['requires_confirmation' => true]);
        $first = $this->service->book($this->type, $this->start(), self::GUEST)['booking'];
        $second = $this->service->book($this->type, $this->start()->addHour(), self::GUEST)['booking'];

        $this->assertSame('requested', $first->status);
        Event::assertDispatchedTimes(BookingRequested::class, 2);
        Event::assertNotDispatched(BookingMade::class);
        $this->service->confirm($first);
        $this->service->confirm($first);
        $this->service->reject($second);
        $this->service->confirm($second);
        $this->assertSame('booked', $first->refresh()->status);
        $this->assertSame('rejected', $second->refresh()->status);
        Event::assertDispatchedTimes(BookingMade::class, 1);
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
    }

    public function test_confirming_a_request_sends_a_manage_link_that_works(): void
    {
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
        $this->type->update(['requires_confirmation' => true]);
        $booking = $this->service->book($this->type, $this->start(), self::GUEST)['booking'];
        $before = $booking->refresh()->token_hash;
        $this->service->confirm($booking);

        $this->assertNotSame($before, $booking->refresh()->token_hash);
        $mails = collect(Mail::mailer()->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage());
        $confirmation = $mails->first(fn ($m) => str_contains((string) $m->getSubject(), 'bestätigt') || str_contains((string) $m->getSubject(), 'confirmed'));
        $this->assertNotNull($confirmation);
        preg_match('#href="([^"]*/manage/[^"]+)"#', $confirmation->getHtmlBody(), $match);
        $this->assertNotEmpty($match, 'The confirmation mail has no manage link.');
        $this->get(html_entity_decode($match[1]))->assertOk();
    }

    public function test_http_rejects_duplicate_out_of_grid_and_short_notice_slots(): void
    {
        Mail::fake();
        $path = self::PREFIX.'beratung/book';
        $input = self::GUEST + ['start' => '2026-12-08T10:00:00Z'];
        $this->postJson($path, $input)->assertOk()->assertJsonPath('status', 'booked')->assertJsonStructure(['manage_url']);
        $this->postJson($path, $input)->assertConflict();
        $this->postJson($path, array_replace($input, ['start' => '2026-12-08T11:01:00Z']))->assertConflict();
        $this->postJson($path, array_replace($input, ['start' => '2026-12-07T08:30:00Z']))->assertConflict();
        $this->assertSame(1, Booking::count());
    }

    public function test_guest_cancellation_form_has_an_optional_reason_that_is_stored(): void
    {
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
        $result = $this->service->book($this->type, $this->start(), self::GUEST);
        $url = self::PREFIX.'manage/'.$result['token'];

        $this->get($url.'/cancel')->assertOk()->assertSee('name="reason"', false);
        $this->post($url.'/cancel', ['reason' => 'Termin passt nicht mehr'])->assertRedirect($url);
        $this->assertSame('Termin passt nicht mehr', $result['booking']->refresh()->meta['cancel_reason']);
    }

    public function test_cancellation_and_confirmation_mails_render_calendar_attachments(): void
    {
        Event::fake([BookingCancelled::class]);
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
        $result = $this->service->book($this->type, $this->start(), self::GUEST);
        $booking = $result['booking'];

        $this->postJson(self::PREFIX.'manage/'.$result['token'].'/cancel')->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertNotNull($booking->refresh()->cancelled_at);
        Event::assertDispatched(BookingCancelled::class, fn ($event) => $event->booking->is($booking));

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(4, $messages);
        $confirmation = $messages[0]->getOriginalMessage();
        $this->assertStringContainsString($result['token'], $confirmation->getHtmlBody());

        foreach ([0 => 'REQUEST', 2 => 'CANCEL', 3 => 'CANCEL'] as $index => $method) {
            $attachment = $messages[$index]->getOriginalMessage()->getAttachments()[0];
            $this->assertSame('booking.ics', $attachment->getFilename());
            $header = $attachment->getPreparedHeaders()->get('Content-Type');
            $this->assertSame('text/calendar', $header->getBody());
            $this->assertSame($method, $header->getParameter('method'));
            $this->assertSame('UTF-8', $header->getParameter('charset'));
            $this->assertStringContainsString("METHOD:$method\r\n", $attachment->getBody());
            $this->assertStringContainsString('UID:'.$booking->external_id."@localhost\r\n", $attachment->getBody());
        }
    }

    public function test_manage_localizes_the_date_and_requires_a_confirmation_step_before_cancelling(): void
    {
        Mail::fake();
        ['booking' => $booking, 'token' => $token] = $this->service->book(
            $this->type, $this->start('2026-12-14T08:00:00Z'), ['timezone' => 'Europe/Berlin', 'language' => 'de'] + self::GUEST
        );
        $url = self::PREFIX.'manage/'.$token;

        app()->setLocale('en');
        $this->get($url)->assertOk()
            ->assertSee('Montag, 14. Dezember 2026, 09:00 (Europe/Berlin)')
            ->assertSee('Status:')->assertSee('Bestätigt')
            ->assertSee('picker.css?v=')
            ->assertSee('href="http://localhost'.$url.'/cancel"', false)
            ->assertDontSee('<form method="post"', false);

        $this->get($url.'/cancel')->assertOk()
            ->assertSee('Möchtest du diesen Termin absagen?')
            ->assertSee('name="_token"', false)
            ->assertSee('method="post" action="http://localhost'.$url.'/cancel"', false);
        $this->assertSame('booked', $booking->refresh()->status);

        $this->post($url.'/cancel')->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Abgesagt')->assertDontSee('Termin absagen');
        $this->assertSame('cancelled', $booking->refresh()->status);
    }

    public function test_manage_shows_the_deadline_and_uses_the_configured_contact_with_host_fallback(): void
    {
        Mail::fake();
        app()->setLocale('de');
        $start = $this->start();
        $result = $this->service->book($this->type, $start, self::GUEST);
        $url = self::PREFIX.'manage/'.$result['token'];
        $this->travelTo($start->subDay());

        config(['statamic-booking.native.contact_email' => 'contact@example.com']);
        $this->get($url)->assertOk()
            ->assertSee('Absagen ist bis 24 Stunden vor dem Termin möglich.')
            ->assertSee('mailto:contact@example.com')
            ->assertDontSee('mailto:host@example.com');
        $this->get($url.'/cancel')->assertRedirect($url);
        $this->postJson($url.'/cancel')->assertConflict();

        config(['statamic-booking.native.contact_email' => null]);
        $this->get($url)->assertOk()->assertSee('mailto:host@example.com');

        config(['statamic-booking.native.host_email' => null]);
        $this->get($url)->assertOk()->assertSee('Absagen ist bis 24 Stunden vor dem Termin möglich.')
            ->assertDontSee('mailto:');
    }

    public function test_manage_asks_guests_without_a_contact_address_to_reach_out_directly(): void
    {
        Mail::fake();
        app()->setLocale('de');
        $start = $this->start();
        $result = $this->service->book($this->type, $start, self::GUEST);
        $url = self::PREFIX.'manage/'.$result['token'];
        $this->travelTo($start->subDay());

        config(['statamic-booking.native.contact_email' => null, 'statamic-booking.native.host_email' => null]);
        $this->get($url)->assertOk()
            ->assertSee('Absagen ist bis 24 Stunden vor dem Termin möglich.')
            ->assertSee('Melde dich bitte direkt bei uns, wenn du den Termin nicht wahrnehmen kannst.')
            ->assertDontSee('mailto:');

        config(['statamic-booking.native.contact_email' => 'contact@example.com']);
        $this->get($url)->assertOk()->assertDontSee('Melde dich bitte direkt bei uns');
    }

    public function test_manage_confirms_a_cancelled_appointment_in_the_guest_locale(): void
    {
        Mail::fake();
        $result = $this->service->book($this->type, $this->start('2026-12-14T08:00:00Z'), self::GUEST + ['language' => 'de']);
        $url = self::PREFIX.'manage/'.$result['token'];
        $this->post($url.'/cancel')->assertRedirect($url);

        $this->get($url)->assertOk()->assertSee('Abgesagt')->assertSee('Dein Termin ist abgesagt.')->assertDontSee('Absagen ist bis');
        app()->setLocale('en');
        $this->get($url)->assertOk()->assertSee('Dein Termin ist abgesagt.');
        $result['booking']->refresh()->update(['type_snapshot' => null]);
        $this->get($url)->assertOk()->assertSee('Your appointment has been cancelled.');
    }

    public function test_exact_cutoff_blocks_cancellation(): void
    {
        Mail::fake();
        $booking = $this->service->book($this->type, $this->start(), self::GUEST)['booking'];

        try {
            $this->service->cancel($booking, $this->start()->subDay());
            $this->fail('Cancellation passed the cutoff.');
        } catch (CancelNotAllowedException) {
            $this->assertSame('booked', $booking->refresh()->status);
            Mail::assertNotQueued(BookingCancelledMail::class);
        }
    }

    public function test_rescheduling_releases_own_slot_and_rolls_back_if_another_is_taken(): void
    {
        Mail::fake();
        Event::fake([BookingRescheduled::class, BookingCancelled::class]);
        $original = $this->service->book($this->type, $this->start(), self::GUEST)['booking'];
        $occupied = $this->service->book($this->type, $this->start()->addHour(), self::GUEST)['booking'];

        try {
            $this->service->reschedule($original, $occupied->scheduled_at->toImmutable());
            $this->fail('An occupied slot was reserved.');
        } catch (SlotTakenException) {
            $this->assertSame('booked', $original->refresh()->status);
            $this->assertNull($original->cancelled_at);
            $this->assertSame(2, Booking::count());
            Mail::assertNotQueued(BookingCancelledMail::class);
            Event::assertNotDispatched(BookingRescheduled::class);
        }

        $result = $this->service->reschedule($original, $this->start()->addMinutes(15));
        $this->assertSame('cancelled', $original->refresh()->status);
        $this->assertSame('booked', $result['booking']->status);
        $this->assertSame($original->external_id, $result['booking']->meta['moved_from']);
        $this->assertNotSame($original->external_id, $result['booking']->external_id);
        $this->assertTrue($result['booking']->is($this->service->findByToken($result['token'])));
        Event::assertDispatched(BookingRescheduled::class, fn ($event) => $event->previousExternalId === $original->external_id
            && $event->booking->is($result['booking']));
        Event::assertNotDispatched(BookingCancelled::class);
    }

    public function test_slots_json_validates_dates_and_active_type(): void
    {
        $path = self::PREFIX.'beratung/slots';
        $this->get($path.'?from=2026-12-08&to=2026-12-08')->assertOk()
            ->assertJsonPath('timezone', 'Europe/Berlin')->assertJsonPath('duration', 30)
            ->assertJsonPath('slots.0.start', '2026-12-08T08:00:00Z');
        $this->get($path.'?from=2026-12-08&to=2027-01-19')->assertOk();
        $this->get($path.'?from=2026-12-08&to=2027-01-20')->assertUnprocessable();
        $this->get($path.'?from=2026-02-31&to=2026-03-01')->assertUnprocessable();
        $this->type->update(['active' => false]);
        $this->get($path.'?from=2026-12-08&to=2026-12-08')->assertNotFound();
    }

    public function test_honeypot_and_required_questions(): void
    {
        Mail::fake();
        $this->type->update(['questions' => [
            ['handle' => 'topic', 'label' => 'Topic', 'type' => 'select', 'required' => true, 'options' => ['news']],
        ]]);
        $path = self::PREFIX.'beratung/book';
        $this->postJson($path, ['website' => 'bot'])->assertOk();
        $this->postJson($path, self::GUEST + ['start' => '2026-12-08T10:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors('answers.topic');
        $this->assertSame(0, Booking::count());
        Mail::assertNothingQueued();
    }

    public function test_manage_renders_guest_time_and_releases_old_booking_in_slot_list(): void
    {
        Mail::fake();
        $result = $this->service->book($this->type, $this->start(), self::GUEST);
        $url = self::PREFIX.'manage/'.$result['token'];
        $this->get($url)->assertOk()->assertSee('Erstgespräch')->assertSee('Tuesday, December 8, 2026, 5:00 AM (America/New_York)');
        $this->get($url.'?reschedule=1')->assertOk()->assertSee('2026-12-08T10:15:00Z');
        $this->get(self::PREFIX.'manage/'.str_repeat('x', 40))->assertNotFound();
        $this->travelTo($this->start()->subDay());
        $this->get($url)->assertOk()->assertDontSee('name="_token"', false);
        $this->postJson($url.'/cancel')->assertConflict();
    }

    public function test_form_booking_and_reschedule_redirect_to_the_current_manage_url(): void
    {
        Mail::fake();
        $response = $this->post(self::PREFIX.'beratung/book', [
            'name' => 'Maria',
            'email' => 'maria@example.com',
            'start' => '2026-12-08T10:00:00+00:00',
        ])->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertSame('Europe/Berlin', Booking::firstOrFail()->timezone);

        $moved = $this->post($url.'/reschedule', ['start' => '2026-12-08T10:15:00Z'])->assertRedirect();
        $newUrl = $moved->headers->get('Location');
        $this->assertNotSame($url, $newUrl);
        $this->get($newUrl)->assertOk()->assertSee('Tuesday, December 8, 2026, 11:15 AM (Europe/Berlin)');
        $this->get($url)->assertOk()->assertSee('Cancelled');
    }

    public function test_rollback_queues_no_mail_and_releases_the_slot(): void
    {
        Mail::fake();
        Event::fake([BookingMade::class]);
        DB::beginTransaction();
        $this->service->book($this->type, $this->start(), self::GUEST);
        DB::rollBack();

        $this->assertSame(0, Booking::count());
        Mail::assertNothingQueued();
        Event::assertNotDispatched(BookingMade::class);
        $this->service->book($this->type, $this->start(), self::GUEST);
        $this->assertSame(1, Booking::count());
    }

    public function test_missing_host_is_logged_once_and_does_not_prevent_guest_mail(): void
    {
        Mail::fake();
        config(['statamic-booking.native.host_email' => '']);
        Log::shouldReceive('warning')->once()->with('statamic-booking: native.host_email is empty.');
        $this->service->book($this->type, $this->start(), self::GUEST);
        $this->service->book($this->type, $this->start()->addHour(), self::GUEST);

        Mail::assertQueuedCount(2);
        Mail::assertNotQueued(HostNotificationMail::class);
    }

    public function test_paid_event_types_are_not_reserved(): void
    {
        Mail::fake();
        $this->type->update(['price_cents' => 0]);

        try {
            $this->service->book($this->type, $this->start(), self::GUEST);
            $this->fail('A priced event was reserved.');
        } catch (\LogicException $exception) {
            $this->assertSame('paid event types need statamic-payments', $exception->getMessage());
        }

        $this->postJson(self::PREFIX.'beratung/book', self::GUEST + ['start' => '2026-12-08T10:00:00Z'])
            ->assertUnprocessable();
        $this->assertSame(0, Booking::count());
        Mail::assertNothingQueued();
    }
}
