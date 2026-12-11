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
use Goldnead\StatamicBooking\Native\Ics;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\BookingReminderMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Goldnead\StatamicBooking\Support\Language;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Antlers;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Statamic;

class BookingFormTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native/intro';

    private const START = '2026-12-08T10:00:00Z';

    private const GUEST = ['start' => self::START, 'name' => 'Maria', 'email' => 'guest@example.com'];

    private EventType $type;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        Statamic::pushWebRoutes(static fn () => Route::get('/!/booking-form-test', static fn () => (string) Antlers::parse(
            '{{ booking:picker type="intro" locale="en" }}{{ booking:calendar type="intro" locale="en" }}', [], true,
        )));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        Schedule::current()->update(['timezone' => 'UTC', 'weekly' => [
            'tue' => [['10:00', '11:30']],
            'wed' => [['10:00', '10:30']],
        ]]);
        $this->type = EventType::create([
            'handle' => 'intro',
            'title' => 'Original appointment',
            'description' => 'Original description',
            'location_type' => 'address',
            'location_value' => 'Original location',
            'duration_minutes' => 30,
        ]);
        config(['statamic-booking.native.host_email' => 'host@example.com']);
        Http::preventStrayRequests();
        Mail::fake();
    }

    public function test_duration_changes_slots_days_and_overlap_but_keeps_the_default_grid(): void
    {
        $this->enableDurations();
        $query = '?from=2026-12-08&to=2026-12-08';
        $this->getJson(self::PREFIX.'/slots'.$query)->assertJsonCount(3, 'slots')->assertJsonPath('duration', 30);
        $this->getJson(self::PREFIX.'/slots'.$query.'&duration=60')->assertJsonPath('duration', 60)
            ->assertJsonPath('slots', [['start' => self::START], ['start' => '2026-12-08T10:30:00Z']]);
        $this->getJson(self::PREFIX.'/days?month=2026-12&duration=60')->assertOk()
            ->assertJsonMissingPath('days.2026-12-09')->assertJsonPath('days.2026-12-08', 2);
        $this->getJson(self::PREFIX.'/slots'.$query.'&duration=45')->assertUnprocessable()->assertJsonValidationErrors('duration');
        $this->getJson(self::PREFIX.'/days?month=2026-12&duration=45')->assertUnprocessable()->assertJsonValidationErrors('duration');
        $this->postJson(self::PREFIX.'/book', self::GUEST + ['duration' => 45])->assertUnprocessable()->assertJsonValidationErrors('duration');
        $this->postJson(self::PREFIX.'/book', self::GUEST + ['duration' => [60]])->assertUnprocessable()->assertJsonValidationErrors('duration');

        $this->postJson(self::PREFIX.'/book', self::GUEST + ['duration' => 60])->assertOk();
        $this->assertSame(60, Booking::query()->sole()->duration_minutes);
        $this->getJson(self::PREFIX.'/slots'.$query)->assertJsonPath('slots', [['start' => '2026-12-08T11:00:00Z']]);
    }

    public function test_coaching_binding_rejects_duration_choices_even_when_inserted_outside_the_cp(): void
    {
        $this->enableDurations();
        $this->type->update(['coaching_session_type_id' => 7]);
        $this->postJson(self::PREFIX.'/book', self::GUEST + ['duration' => 60])
            ->assertUnprocessable()->assertJsonValidationErrors('duration');
        $this->assertSame(0, Booking::query()->count());
    }

    public function test_existing_bookings_keep_the_original_buffers_when_the_type_changes(): void
    {
        $this->type->update(['buffer_after_minutes' => 30]);
        $this->postJson(self::PREFIX.'/book', self::GUEST)->assertOk();
        $this->type->update(['buffer_after_minutes' => 0]);

        $this->getJson(self::PREFIX.'/slots?from=2026-12-08&to=2026-12-08')
            ->assertJsonPath('slots', [['start' => '2026-12-08T11:00:00Z']]);
    }

    public function test_forms_render_options_and_show_native_validation_errors_at_the_questions(): void
    {
        $this->enableDurations();
        $this->addQuestions();
        $url = '/!/booking-form-test?booking_type=intro&booking_duration=60';

        $this->get($url)->assertOk()
            ->assertSee('name="booking_duration"', false)->assertSee('name="duration" value="60"', false)
            ->assertSee('Extended · 60 min · Free')
            ->assertSee('type="tel"', false)->assertSee('name="answers[method]"', false)
            ->assertSee('Contact method (required)')->assertSee('name="timezone" value="UTC"', false);
        $this->get('/!/statamic-booking/native/assets/booking-options.js')->assertOk();

        $this->from($url)->post(self::PREFIX.'/book', self::GUEST + [
            '_booking_calendar' => 'booking-calendar-intro-1', '_booking_type' => 'intro',
            'duration' => 60, 'answers' => ['phone' => 'no number', 'method' => 'unknown'],
        ])->assertRedirect($url.'#booking-calendar-intro-1')->assertSessionHasErrors(['answers.phone', 'answers.method']);
        $error = session('errors')->first('answers.phone');
        $this->get($url)->assertOk()->assertSee('data-field-error="answers.phone"', false)->assertSee($error)->assertSee('value="no number"', false);

        $this->postJson(self::PREFIX.'/book', self::GUEST + ['timezone' => 'Wrong/Zone'])
            ->assertUnprocessable()->assertJsonValidationErrors(['timezone', 'answers.method']);
    }

    public function test_answers_and_snapshot_survive_event_type_edits_in_mail_management_ics_and_cp(): void
    {
        $this->addQuestions();
        Event::fake([BookingMade::class, BookingCancelled::class]);
        $url = $this->postJson(self::PREFIX.'/book', self::GUEST + [
            'timezone' => 'Asia/Tokyo', 'answers' => ['phone' => '+49 (30) 123456', 'method' => 'Phone'],
        ])->assertOk()->json('manage_url');
        $booking = Booking::query()->sole();
        $this->assertSame(['phone' => '+49 (30) 123456', 'method' => 'Phone', 'subscribe' => false], $booking->meta['answers']);
        $this->assertSame('en', $booking->type_snapshot['language']);
        $labelled = ['handle' => 'method', 'label' => 'Contact method', 'value' => 'Phone'];
        Event::assertDispatched(BookingMade::class, fn ($event) => $event->payload['answers'][1] === $labelled);

        $this->type->update([
            'title' => 'New title', 'description' => 'New description', 'location_value' => 'New location',
            'cancel_cutoff_hours' => 100, 'questions' => [],
        ]);
        $this->get($url)->assertOk()->assertSee('Original appointment')->assertSee('Original location')
            ->assertSee('7:00 PM (Asia/Tokyo)')->assertSee('Reschedule')->assertDontSee('New title');

        foreach ([BookingConfirmationMail::class, HostNotificationMail::class] as $class) {
            Mail::assertQueued($class, function ($mail): bool {
                $html = $mail->render();

                return str_contains($html, 'Contact method: Phone')
                    && str_contains($html, 'Email updates: No')
                    && str_contains($html, 'Original location')
                    && str_contains($html, 'Asia/Tokyo');
            });
        }

        $ics = Ics::render($booking->fresh(), $this->type, null);
        $this->assertStringContainsString('SUMMARY:Original appointment', $ics);
        $this->assertStringContainsString('DESCRIPTION:Original description', $ics);
        $this->assertStringContainsString('LOCATION:Original location', $ics);
        $this->assertStringContainsString('DTSTART;TZID=Asia/Tokyo:20261208T190000', $ics);

        config()->set('statamic.editions.pro', true);
        $role = tap(Role::make('bookings-viewer')->addPermission('access cp')->addPermission('access bookings utility'))->save();
        $this->actingAs(tap(User::make()->email('viewer@example.com')->assignRole($role))->save());
        $this->getJson('/cp/utilities/bookings')->assertOk()
            ->assertJsonPath('data.0.event_type', 'Original appointment')
            ->assertJsonPath('data.0.answers.1', $labelled);
        $this->getJson('/cp/booking/agenda/bookings/'.$booking->id)->assertOk()
            ->assertJsonPath('event_type', 'Original appointment')->assertJsonPath('labelled_answers.1', $labelled);

        $this->postJson($url.'/cancel')->assertOk();
        Event::assertDispatched(BookingCancelled::class, fn ($event) => $event->payload['answers'][1] === $labelled);
    }

    public function test_rescheduling_keeps_answers_and_duration_after_the_choice_was_removed(): void
    {
        $this->enableDurations();
        $this->addQuestions();
        Event::fake([BookingRequested::class, BookingRescheduled::class]);
        $this->type->update(['requires_confirmation' => true]);
        $url = $this->postJson(self::PREFIX.'/book', self::GUEST + [
            'duration' => 60, 'answers' => ['method' => 'Phone'],
        ])->assertOk()->json('manage_url');
        $old = Booking::query()->sole();
        Event::assertDispatched(BookingRequested::class, fn ($event) => $event->payload['answers'][0]['label'] === 'Contact method');

        $this->type->update(['durations' => null, 'questions' => null, 'requires_confirmation' => false]);
        $this->postJson($url.'/reschedule', ['start' => '2026-12-08T10:30:00Z'])->assertOk()->assertJsonPath('status', 'requested');
        $new = Booking::query()->where('status', 'requested')->sole();
        $this->assertSame(60, $new->duration_minutes);
        $this->assertSame($old->type_snapshot, $new->type_snapshot);
        $this->assertSame($old->meta['answers'], $new->meta['answers']);
        Event::assertDispatched(BookingRescheduled::class, fn ($event) => $event->payload['answers'][0]['label'] === 'Contact method');
    }

    public function test_reminder_uses_snapshot_and_legacy_booking_uses_live_settings(): void
    {
        $this->type->update(['reminder_minutes_before' => 30]);
        $first = app(BookingService::class)->book($this->type, CarbonImmutable::parse(self::START), self::GUEST)['booking'];
        $legacy = $first->replicate();
        $legacy->fill(['external_id' => 'legacy-booking', 'token_hash' => null, 'type_snapshot' => null])->save();
        $this->type->update(['title' => 'Edited title', 'location_value' => 'Edited location', 'reminder_minutes_before' => null]);
        $this->assertSame('Edited title', $legacy->refresh()->snapshot()->title);
        $this->travelTo(CarbonImmutable::parse('2026-12-08T09:30:00Z'));
        $this->artisan('statamic:booking:reminders')->assertSuccessful();
        $this->assertNotNull($first->refresh()->reminder_sent_at);
        $this->assertNull($legacy->refresh()->reminder_sent_at);
        Mail::assertQueued(BookingReminderMail::class, fn ($mail) => $mail->title === 'Original appointment'
            && $mail->locationLabel === 'Original location');
    }

    public function test_redirect_only_contains_public_booking_parameters_and_preserves_url_parts(): void
    {
        $this->type->update(['redirect_url' => 'https://example.test/thanks?campaign=a%20b&event_type=stale#done']);
        $target = 'https://example.test/thanks?campaign=a%20b&booking_status=booked&event_type=intro&start=2026-12-08T10%3A00%3A00Z#done';
        $this->postJson(self::PREFIX.'/book', self::GUEST)->assertExactJson(['status' => 'booked', 'redirect_url' => $target]);
        $this->type->update(['requires_confirmation' => true]);
        $this->post(self::PREFIX.'/book', array_replace(self::GUEST, ['start' => '2026-12-08T10:30:00Z']))
            ->assertRedirect(str_replace(['status=booked', 'T10%3A00'], ['status=requested', 'T10%3A30'], $target))
            ->assertHeader('Referrer-Policy', 'no-referrer');
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => str_contains($mail->manageUrl, '/manage/'));
    }

    public function test_relative_redirect_works_for_json_and_html_bookings(): void
    {
        $this->type->update(['redirect_url' => '/f/danke']);
        $target = '/f/danke?booking_status=booked&event_type=intro&start=2026-12-08T10%3A00%3A00Z';
        $this->postJson(self::PREFIX.'/book', self::GUEST)->assertJsonPath('redirect_url', $target);
        $this->post(self::PREFIX.'/book', ['start' => '2026-12-08T10:30:00Z'] + self::GUEST)
            ->assertHeader('Location', str_replace('T10%3A00', 'T10%3A30', $target));
    }

    public function test_unsafe_relative_redirects_keep_the_manage_link(): void
    {
        foreach (['//evil.test', '/\evil.test', "/\t/evil.test"] as $index => $url) {
            $this->type->update(['redirect_url' => $url]);
            $this->postJson(self::PREFIX.'/book', [
                'start' => CarbonImmutable::parse(self::START)->addMinutes(30 * $index)->toIso8601ZuluString(),
            ] + self::GUEST)->assertOk()->assertJsonMissingPath('redirect_url')->assertJsonStructure(['manage_url']);
        }
    }

    public function test_missing_or_unusable_redirect_keeps_the_manage_link(): void
    {
        foreach ([null, 'javascript:alert(1)', 'data:text/html,test'] as $index => $url) {
            $this->type->update(['redirect_url' => $url]);
            $result = $this->postJson(self::PREFIX.'/book', array_replace(self::GUEST, [
                'start' => CarbonImmutable::parse(self::START)->addMinutes(30 * $index)->toIso8601ZuluString(),
            ]))->assertOk()->assertJsonMissingPath('redirect_url');
            $this->assertStringContainsString('/manage/', $result->json('manage_url'));
        }
    }

    public function test_move_without_snapshot_keeps_the_old_booking_duration(): void
    {
        $booking = app(BookingService::class)->book($this->type, CarbonImmutable::parse(self::START), self::GUEST)['booking'];
        $booking->update(['type_snapshot' => null]);
        $this->type->update(['duration_minutes' => 60]);
        $this->assertSame(30, $booking->refresh()->duration_minutes);

        $moved = app(BookingService::class)->reschedule($booking, CarbonImmutable::parse('2026-12-08T10:30:00Z'))['booking'];
        $this->assertSame(30, $moved->duration_minutes);
        $this->assertSame(60, $this->type->refresh()->duration_minutes);
    }

    public function test_guest_language_only_applies_to_existing_language_folders(): void
    {
        $bad = app(BookingService::class)->book($this->type, CarbonImmutable::parse(self::START), self::GUEST + ['language' => 'xx'])['booking'];
        $this->assertSame(Language::forType($this->type), $bad->snapshotLanguage());
        $good = app(BookingService::class)->book($this->type, CarbonImmutable::parse('2026-12-08T10:30:00Z'), self::GUEST + ['language' => 'de-AT'])['booking'];
        $this->assertSame('de', $good->snapshotLanguage());

        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->hasTo('guest@example.com') && $mail->locale === 'de');
    }

    public function test_reminder_query_skips_appointments_beyond_the_longest_lead(): void
    {
        $this->type->update(['reminder_minutes_before' => 60]);
        $near = app(BookingService::class)->book($this->type, CarbonImmutable::parse(self::START), self::GUEST)['booking'];
        $far = $near->replicate();
        $far->fill(['external_id' => 'far', 'token_hash' => null, 'scheduled_at' => '2027-01-20 10:00:00'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-08T09:30:00Z'));

        DB::enableQueryLog();
        $this->artisan('statamic:booking:reminders')->assertSuccessful();
        $bounded = collect(DB::getQueryLog())->contains(fn ($q) => str_contains($q['query'], 'scheduled_at') && in_array('2026-12-08 10:30:00', $q['bindings'], true));
        $this->assertTrue($bounded);
        $this->assertNotNull($near->refresh()->reminder_sent_at);
        $this->assertNull($far->refresh()->reminder_sent_at);
    }

    public function test_duration_parameter_is_ignored_without_multiple_durations(): void
    {
        $this->getJson(self::PREFIX.'/slots?from=2026-12-08&to=2026-12-08&duration=45')->assertOk()->assertJsonPath('duration', 30);
        $this->postJson(self::PREFIX.'/book', self::GUEST + ['duration' => 45])->assertOk();
        $this->assertSame(30, Booking::query()->sole()->duration_minutes);
    }

    private function enableDurations(): void
    {
        $this->type->update(['durations' => [
            ['minutes' => 30, 'price_cents' => null, 'label' => null],
            ['minutes' => 60, 'price_cents' => null, 'label' => 'Extended'],
        ]]);
    }

    private function addQuestions(): void
    {
        $this->type->update(['questions' => [
            ['handle' => 'phone', 'label' => 'Phone number', 'type' => 'phone'],
            ['handle' => 'method', 'label' => 'Contact method', 'type' => 'radio', 'options' => ['Phone', 'Email'], 'required' => true],
            ['handle' => 'subscribe', 'label' => 'Email updates', 'type' => 'checkbox'],
        ]]);
    }
}
