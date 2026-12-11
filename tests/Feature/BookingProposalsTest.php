<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Actions\ConfirmBooking;
use Goldnead\StatamicBooking\Actions\ProposeBooking;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\BookingProposedMail;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class BookingProposalsTest extends TestCase
{
    private EventType $type;

    private BookingService $service;

    private Booking $booking;

    private CarbonImmutable $original;

    private CarbonImmutable $alternative;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        Schedule::current()->update(['weekly' => [
            'mon' => [['09:00', '17:00']],
            'tue' => [['09:00', '17:00']],
            'wed' => [['09:00', '17:00']],
        ]]);
        $this->type = EventType::create([
            'handle' => 'beratung', 'title' => 'Erstgespräch', 'duration_minutes' => 30,
            'requires_confirmation' => true, 'language' => 'de',
        ]);
        $this->service = app(BookingService::class);
        $this->original = CarbonImmutable::parse('2026-12-08T10:00:00Z');
        $this->alternative = CarbonImmutable::parse('2026-12-09T10:00:00Z');
        Mail::fake();
        $this->booking = $this->service->book($this->type, $this->original, [
            'name' => 'Maria', 'email' => 'maria@example.com', 'timezone' => 'America/New_York',
        ])['booking'];
    }

    public function test_cp_saves_proposals_holds_the_alternatives_and_frees_the_original(): void
    {
        $this->signInAsHost();

        $url = '/cp/booking/bookings/actions';
        $selection = ['selections' => [$this->booking->id]];
        $actions = collect($this->postJson($url.'/list', $selection)->assertOk()->json())->keyBy('handle');
        $this->assertTrue($actions[ProposeBooking::handle()]['confirm']);
        $this->assertSame('proposal_slot', $actions[ProposeBooking::handle()]['fields'][0]['type']);

        $this->getJson('/cp/booking/bookings/'.$this->booking->id.'/proposal-slots?date=2026-12-09')
            ->assertOk()->assertJsonFragment([$this->alternative->toIso8601ZuluString()]);

        $this->postJson($url, $selection + [
            'action' => ProposeBooking::handle(),
            'values' => [
                'first' => $this->alternative->toIso8601ZuluString(),
                'second' => $this->alternative->addHour()->toIso8601ZuluString(),
                'note' => "Hallo\x01 Maria",
            ],
        ])->assertOk()->assertJsonPath('success', true);

        $this->booking->refresh();
        $this->assertSame(Booking::STATUS_REQUESTED, $this->booking->status);
        $this->assertCount(2, $this->booking->meta['proposals']);
        $this->assertSame('2026-12-09 08:00:00', $this->booking->meta['proposals_expire_at']);
        $this->assertNull(CalendarSubject::forBooking($this->booking)->details('google'));

        $slots = app(SlotFinder::class);
        $this->assertTrue($slots->isFree($this->type, $this->original));
        $this->assertFalse($slots->isFree($this->type, $this->alternative));
        $this->assertFalse($slots->isFree($this->type, $this->alternative->addHour()));
        Mail::assertQueued(BookingProposedMail::class, fn ($mail) => $mail->note === 'Hallo Maria'
            && str_contains($mail->choices[0]['label'], '05:00')
            && str_contains($mail->render(), 'Keiner passt'));
    }

    public function test_get_is_read_only_and_post_confirms_the_selected_time(): void
    {
        Event::fake([BookingMade::class]);
        $url = $this->offer();
        $before = $this->booking->refresh()->getAttributes();

        $this->get($url)->assertOk()->assertSee('Termin bestätigen')->assertSee('America/New_York');
        $this->assertSame($before, $this->booking->refresh()->getAttributes());
        Event::assertNotDispatched(BookingMade::class);

        $this->post($url)->assertRedirect();
        $this->assertSame(Booking::STATUS_BOOKED, $this->booking->refresh()->status);
        $this->assertTrue($this->booking->scheduled_at->equalTo($this->alternative));
        $this->assertArrayNotHasKey('proposals', $this->booking->meta);
        $this->assertTrue(app(SlotFinder::class)->isFree($this->type, $this->alternative->addHour()));
        Event::assertDispatchedTimes(BookingMade::class, 1);
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->bookingStatus === Booking::STATUS_BOOKED);
    }

    public function test_a_new_conflict_does_not_change_the_request(): void
    {
        $url = $this->offer();
        Block::create(['starts_at' => $this->alternative, 'ends_at' => $this->alternative->addHour()]);
        $before = $this->booking->refresh()->getAttributes();

        $this->post($url)->assertConflict()->assertSee('Neuen Termin auswählen');
        $this->assertSame($before, $this->booking->refresh()->getAttributes());
    }

    public function test_expired_proposals_release_the_slots_and_the_command_declines_the_request(): void
    {
        config(['statamic-booking.native.proposal_hold_hours' => 1]);
        $url = $this->offer();
        Event::fake([BookingCancelled::class]);
        $this->travel(1)->hour();

        $this->assertFalse(app(SlotFinder::class)->isFree($this->type, $this->original));

        $this->assertTrue(app(SlotFinder::class)->isFree($this->type, $this->alternative));
        $this->get($url)->assertConflict();
        $this->post($url)->assertConflict();
        $this->artisan('statamic:booking:release-holds')->assertSuccessful();
        $this->artisan('statamic:booking:release-holds')->assertSuccessful();
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
        $this->assertTrue(app(SlotFinder::class)->isFree($this->type, $this->original));
        $this->get($url)->assertConflict()->assertSee('Neuen Termin auswählen');

        $this->assertSame(Booking::STATUS_REJECTED, $this->booking->refresh()->status);
        $this->assertArrayNotHasKey('proposals', $this->booking->meta);
        $this->assertSame('Die vorgeschlagenen Termine sind abgelaufen.', $this->booking->meta['cancel_reason']);
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->bookingStatus === Booking::STATUS_REJECTED
            && str_contains($mail->render(), 'Neuen Termin auswählen'));
    }

    public function test_host_can_confirm_the_original_or_reject_the_request(): void
    {
        $this->offer();
        $this->service->confirm($this->booking);

        $this->assertSame(Booking::STATUS_BOOKED, $this->booking->refresh()->status);
        $this->assertTrue($this->booking->scheduled_at->equalTo($this->original));
        $this->assertArrayNotHasKey('proposals', $this->booking->meta);
        $this->assertTrue(app(SlotFinder::class)->isFree($this->type, $this->alternative));

        $this->booking = $this->service->book($this->type, $this->original->addHour(), [
            'name' => 'Sam', 'email' => 'sam@example.com',
        ])['booking'];
        $this->offer();
        $this->service->reject($this->booking);

        $this->assertSame(Booking::STATUS_REJECTED, $this->booking->refresh()->status);
        $this->assertArrayNotHasKey('proposals', $this->booking->meta);
        $this->assertTrue(app(SlotFinder::class)->isFree($this->type, $this->alternative));
    }

    public function test_host_cannot_double_book_the_released_original_time(): void
    {
        $url = $this->offer();
        $this->service->book($this->type, $this->original, ['name' => 'Sam', 'email' => 'sam@example.com']);

        try {
            $this->service->confirm($this->booking);
            $this->fail('The original time has already been booked.');
        } catch (ValidationException) {
            $this->assertSame(Booking::STATUS_REQUESTED, $this->booking->refresh()->status);
            $this->assertArrayHasKey('proposals', $this->booking->meta);
        }

        $this->post($url)->assertRedirect();
        $this->assertTrue($this->booking->refresh()->scheduled_at->equalTo($this->alternative));
    }

    public function test_cp_slot_conflicts_return_failure_toasts(): void
    {
        $this->signInAsHost();
        $this->offer();
        $this->service->book($this->type, $this->original, ['name' => 'Sam', 'email' => 'sam@example.com']);
        $start = $this->alternative->addHours(2);
        Block::create(['starts_at' => $start, 'ends_at' => $start->addHour()]);
        $before = $this->booking->refresh()->getAttributes();

        $url = '/cp/booking/bookings/actions';
        $selection = ['selections' => [$this->booking->id]];
        $message = __('statamic-booking::native.slot_taken');
        $this->postJson($url, $selection + ['action' => ConfirmBooking::handle()])
            ->assertOk()->assertJsonPath('success', false)->assertJsonPath('message', $message);
        $this->postJson($url, $selection + [
            'action' => ProposeBooking::handle(),
            'values' => ['first' => $this->alternative->toIso8601ZuluString(), 'second' => $start->toIso8601ZuluString()],
        ])->assertOk()->assertJsonPath('success', false)->assertJsonPath('message', $message);

        $this->assertSame($before, $this->booking->refresh()->getAttributes());
    }

    public function test_paid_group_and_collective_bookings_cannot_be_offered_alternatives(): void
    {
        $this->signInAsHost();
        foreach ([EventType::KIND_GROUP, EventType::KIND_COLLECTIVE, EventType::KIND_SINGLE] as $kind) {
            $this->type->update(['kind' => $kind]);
            $this->booking->update(['meta' => $kind === EventType::KIND_SINGLE
                ? $this->booking->meta + ['payment_id' => 'paid-booking']
                : $this->booking->meta]);
            $before = $this->booking->refresh()->getAttributes();
            $actions = $this->postJson('/cp/booking/bookings/actions/list', ['selections' => [$this->booking->id]])
                ->assertOk()->json();
            $this->assertNotContains(ProposeBooking::handle(), array_column($actions, 'handle'));

            try {
                $this->service->propose($this->booking, [$this->alternative]);
                $this->fail('This booking cannot receive proposals.');
            } catch (ValidationException) {
                $this->assertSame($before, $this->booking->refresh()->getAttributes());
            }
        }

        Mail::assertNotQueued(BookingProposedMail::class);
    }

    public function test_unknown_token_and_indices_outside_the_offer_cannot_accept(): void
    {
        $url = $this->offer();
        $before = $this->booking->refresh()->getAttributes();

        $foreignUrl = preg_replace('~/manage/[^/]+/~', '/manage/'.str_repeat('f', 40).'/', $url);
        $this->post($foreignUrl)->assertNotFound();
        $this->post(substr($url, 0, -1).'2')->assertConflict();
        $this->post(substr($url, 0, -1).'3')->assertNotFound();

        $this->assertSame($before, $this->booking->refresh()->getAttributes());
    }

    public function test_guest_can_close_the_request_without_accepting_a_proposal(): void
    {
        config(['statamic-booking.native.host_email' => 'host@example.com']);
        Event::fake([BookingCancelled::class]);
        $acceptUrl = $this->offer();
        $mail = Mail::queued(BookingProposedMail::class)->last();
        $url = $mail->declineUrl;
        $this->travelTo($this->original);
        $before = $this->booking->refresh()->getAttributes();

        $this->assertStringContainsString($url, $mail->render());
        $this->get($acceptUrl)->assertOk()->assertSee($url);
        $foreignUrl = substr($url, 0, strpos($url, '/manage/')).'/manage/'.str_repeat('f', 40).'/decline-proposals';
        $this->get($foreignUrl)->assertNotFound();
        $this->post($foreignUrl)->assertNotFound();
        $this->get($url)->assertOk()->assertSee('Anfrage schließen');
        $this->assertSame($before, $this->booking->refresh()->getAttributes());
        Event::assertNotDispatched(BookingCancelled::class);

        $this->post($url)->assertOk()->assertSee('Deine Terminanfrage wurde geschlossen.')
            ->assertSee(route('statamic-booking.native.embed', ['type' => $this->type->handle, 'lang' => 'de']));
        $this->assertSame(Booking::STATUS_CANCELLED, $this->booking->refresh()->status);
        $this->assertSame('Keiner der vorgeschlagenen Termine passt.', $this->booking->meta['cancel_reason']);
        $this->assertArrayNotHasKey('proposals', $this->booking->meta);
        $this->assertTrue(app(SlotFinder::class)->isFree($this->type, $this->alternative));
        $this->post($url)->assertConflict();
        $this->post($acceptUrl)->assertConflict();
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
        Event::assertDispatched(BookingCancelled::class, fn ($event) => $event->byGuest);
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->forHost && $mail->hasTo('host@example.com'));
    }

    public function test_proposal_notes_and_cancellation_reasons_render_as_plain_text(): void
    {
        $text = '[Hier](https://evil.example) <script>
# *fett* _kursiv_ `Code` ! \\';
        $this->service->propose($this->booking, [$this->alternative], $text);
        $proposal = Mail::queued(BookingProposedMail::class)->last();
        $this->service->reject($this->booking, $text);
        $cancellation = Mail::queued(BookingCancelledMail::class)->first();

        foreach ([$proposal, $cancellation] as $mail) {
            $html = $mail->render();
            $this->assertStringNotContainsString('href="https://evil.example"', $html);
            $this->assertStringNotContainsString('<script>', $html);
            $this->assertStringContainsString('[Hier](https://evil.example) &lt;script&gt;', str_replace("\u{200B}", '', $html));
            $this->assertStringContainsString('# *fett* _kursiv_ `Code` ! \\', $html);
        }

        $this->assertStringNotContainsString($proposal->appointmentText, $proposal->render());
    }

    private function signInAsHost(): void
    {
        config(['statamic.editions.pro' => true]);
        $role = Role::make('bookings')->addPermission('access cp')->addPermission('access bookings utility')->addPermission('manage bookings');
        $role->save();
        $user = User::make()->email('host@example.com')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    private function offer(): string
    {
        $this->service->propose($this->booking, [$this->alternative, $this->alternative->addHour()]);

        return Mail::queued(BookingProposedMail::class)->last()->choices[0]['url'];
    }
}
