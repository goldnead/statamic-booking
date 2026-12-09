<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Models\SingleLink;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Calendars\BookingEventDetails;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\BookingReminderMail;
use Goldnead\StatamicBooking\Native\Mail\ConferenceFailedMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Goldnead\StatamicBooking\Native\Mail\MeetingLinkMail;
use Goldnead\StatamicBooking\Support\Language;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Antlers;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Statamic;

/**
 * One language per booking: the files of every language agree, no view carries a text of its own,
 * and a page, a mail or a calendar entry is written in the language of the event type (and later
 * of the booking), not in the locale of whoever triggers it.
 */
class LanguageTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native';

    private const GUEST = ['name' => 'Maria', 'email' => 'guest@example.com', 'timezone' => 'Europe/Berlin'];

    private EventType $type;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        Statamic::pushWebRoutes(static fn () => Route::get('/!/language-test/{mode}', static fn (string $mode) => (string) Antlers::parse(
            $mode === 'param'
                ? '{{ booking:picker type="intro" locale="de" }}{{ booking:calendar type="intro" locale="de" }}'
                : '{{ booking:picker type="intro" }}{{ booking:calendar type="intro" }}',
            [], true,
        )));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        app()->setLocale('de');
        Language::flush();
        Schedule::current()->update(['timezone' => 'Europe/Berlin', 'weekly' => ['tue' => [['13:00', '15:00']]]]);
        $this->type = EventType::create([
            'handle' => 'intro', 'title' => 'Intro call', 'duration_minutes' => 30, 'language' => 'en',
            'location_type' => 'address', 'location_value' => 'Main street 1', 'reminder_minutes_before' => 60,
        ]);
        config(['statamic-booking.native.host_email' => 'host@example.com']);
        Mail::fake();
    }

    private function book(?EventType $type = null, array $guest = []): Booking
    {
        return app(BookingService::class)->book(
            $type ?? $this->type, CarbonImmutable::parse('2026-12-08T12:00:00Z'), $guest + self::GUEST,
        )['booking'];
    }

    // The files

    /** @return array<string, string> */
    private function flat(array $messages, string $prefix = ''): array
    {
        $flat = [];
        foreach ($messages as $key => $value) {
            is_array($value) ? $flat += $this->flat($value, $prefix.$key.'.') : $flat[$prefix.$key] = (string) $value;
        }

        return $flat;
    }

    /** @return list<string> */
    private function placeholders(string $text): array
    {
        preg_match_all('/:[A-Za-z_]+/', $text, $found);
        sort($found[0]);

        return $found[0];
    }

    public function test_every_language_has_the_keys_and_placeholders_of_german_and_no_dash_in_a_text(): void
    {
        $languages = Language::available();
        $this->assertContains('de', $languages);
        $this->assertContains('en', $languages);

        foreach (['cp', 'messages', 'native', 'settings'] as $file) {
            $reference = $this->flat(require __DIR__.'/../../lang/de/'.$file.'.php');
            foreach ($languages as $language) {
                $path = __DIR__.'/../../lang/'.$language.'/'.$file.'.php';
                $this->assertFileExists($path, "lang/$language/$file.php is missing.");
                $messages = $this->flat(require $path);

                $this->assertSame([], array_values(array_diff(array_keys($reference), array_keys($messages))), "lang/$language/$file.php lacks keys.");
                $this->assertSame([], array_values(array_diff(array_keys($messages), array_keys($reference))), "lang/$language/$file.php has extra keys.");
                foreach ($messages as $key => $text) {
                    $this->assertSame($this->placeholders($reference[$key]), $this->placeholders($text), "$language/$file.$key changes the placeholders.");
                    $this->assertStringNotContainsString("\u{2014}", $text, "$language/$file.$key has an em dash.");
                    $this->assertStringNotContainsString("\u{2013}", $text, "$language/$file.$key has an en dash.");
                }
            }
        }

        $this->assertSame([], glob(__DIR__.'/../../lang/*/*.php') === false ? [] : array_diff(
            array_map(fn ($path) => basename($path), glob(__DIR__.'/../../lang/de/*.php') ?: []),
            array_map(fn ($path) => basename($path), glob(__DIR__.'/../../lang/en/*.php') ?: []),
        ));
    }

    public function test_views_carry_no_visible_text_of_their_own(): void
    {
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../resources/views', \FilesystemIterator::SKIP_DOTS));
        $checked = 0;

        foreach ($views as $file) {
            if (! str_ends_with($file->getPathname(), '.blade.php')) {
                continue;
            }
            $checked++;
            $source = (string) file_get_contents($file->getPathname());
            // Expressions, comments, PHP blocks, styles, scripts and directives (with their arguments) are not text.
            $source = (string) preg_replace(
                ['/\{\{--.*?--\}\}/s', '/@php.*?@endphp/s', '/<style\b.*?<\/style>/s', '/<script\b.*?<\/script>/s', '/\{!!.*?!!\}/s', '/\{\{.*?\}\}/s'],
                '', $source,
            );
            $source = (string) preg_replace('/@\w+\s*(\((?:[^()]++|(?1))*\))?/', '', $source);
            // Attributes a reader or a screen reader gets to see.
            foreach (['aria-label', 'title', 'alt', 'placeholder'] as $attribute) {
                $this->assertSame(0, preg_match('/\s'.$attribute.'="[^"]*[A-Za-zÄÖÜäöü]{2,}[^"]*"/', $source), $file->getFilename().': literal '.$attribute.' text.');
            }
            $text = trim((string) preg_replace('/<(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>/s', ' ', $source));
            $this->assertDoesNotMatchRegularExpression('/[A-Za-zÄÖÜäöüß]{2,}/', $text, $file->getFilename().' has text outside a language file: '.$text);
        }

        $this->assertGreaterThan(10, $checked);
    }

    public function test_front_end_scripts_take_their_texts_from_data_attributes(): void
    {
        foreach (['picker.js', 'calendar.js', 'booking-options.js', 'embed-frame.js'] as $script) {
            $source = (string) file_get_contents(__DIR__.'/../../resources/dist-front/'.$script);
            $this->assertDoesNotMatchRegularExpression('/[\'"`][^\'"`\n]*\b(Termin|Buchung|Bitte|Fehler|Appointment|Please|Error|Loading)\b[^\'"`\n]*[\'"`]/', $source, $script);
        }
    }

    // Pages

    public function test_the_page_follows_the_language_of_the_event_type_the_tag_parameter_and_the_query(): void
    {
        $embed = self::PREFIX.'/embed/intro';
        $this->get($embed)->assertOk()->assertSee('lang="en"', false)->assertSee('>Book<', false)->assertSee('1:00 PM')->assertDontSee('Buchen');
        // Only a shipped language is taken from the query.
        $this->get($embed.'?lang=de')->assertOk()->assertSee('>Buchen<', false)->assertSee('13:00')->assertDontSee('1:00 PM'); // not bare "PM": the random form proof can contain it
        $this->get($embed.'?lang=xx')->assertSee('>Book<', false);
        $this->get($embed.'?lang=../../etc')->assertSee('>Book<', false);

        $this->type->update(['language' => 'de']);
        $this->get($embed)->assertSee('>Buchen<', false)->assertSee('13:00');

        // No language on the type: the application locale.
        $this->type->update(['language' => null]);
        app()->setLocale('en');
        $this->get($embed)->assertSee('>Book<', false);
        app()->setLocale('de');
        $this->get($embed)->assertSee('>Buchen<', false);
    }

    public function test_tag_follows_type_language_and_the_locale_parameter_overrides_it(): void
    {
        $page = $this->get('/!/language-test/type')->assertOk();
        $page->assertSee('>Book<', false)->assertSee('Available days')->assertDontSee('Buchen');

        $this->get('/!/language-test/param')->assertOk()->assertSee('>Buchen<', false)->assertSee('Verfügbare Tage')->assertDontSee('>Book<', false);
    }

    public function test_booking_made_on_a_page_in_another_language_keeps_that_language(): void
    {
        $start = '2026-12-08T12:00:00Z';
        $this->post(self::PREFIX.'/intro/book', ['start' => $start, 'language' => 'de'] + self::GUEST)->assertRedirect();
        $this->assertSame('de', Booking::query()->latest('id')->first()->type_snapshot['language']);

        // A value that is not a shipped language is not stored.
        $this->post(self::PREFIX.'/intro/book', ['start' => '2026-12-08T12:30:00Z', 'language' => 'xx'] + self::GUEST)->assertRedirect();
        $this->assertSame('en', Booking::query()->latest('id')->first()->type_snapshot['language']);
    }

    public function test_the_single_use_link_and_its_gone_page_follow_the_type(): void
    {
        $link = SingleLink::issue($this->type->id);
        $token = $link->token;
        $this->get(self::PREFIX.'/once/'.$token)->assertOk()->assertSee('lang="en"', false)->assertSee('>Book<', false);

        $link->update(['used_at' => now()]);
        $this->get(self::PREFIX.'/once/'.$token)->assertStatus(410)->assertSee('This link has already been used.')->assertSee('lang="en"', false);

        $this->type->update(['language' => 'de']);
        $this->get(self::PREFIX.'/once/'.$token)->assertStatus(410)->assertSee('Dieser Link wurde bereits benutzt.');
    }

    public function test_the_manage_page_keeps_the_language_of_the_booking_after_the_type_changes(): void
    {
        $result = app(BookingService::class)->book($this->type, CarbonImmutable::parse('2026-12-08T12:00:00Z'), self::GUEST);
        $url = self::PREFIX.'/manage/'.$result['token'];

        $this->get($url)->assertOk()->assertSee('lang="en"', false)->assertSee('Reschedule')->assertSee('Tuesday, December 8, 2026, 1:00 PM');

        $this->type->update(['language' => 'de']);
        app()->setLocale('de');
        $this->get($url)->assertOk()->assertSee('Reschedule')->assertSee('Cancel')->assertDontSee('Verschieben');

        // The cancel confirmation and the answer to a failed submit use it as well.
        $this->get($url.'/cancel')->assertOk()->assertSee('Do you want to cancel this appointment?');
        $this->assertSame('de', app()->getLocale(), 'The request must not leave its language behind.');
    }

    // Mails

    public function test_mails_of_a_booking_use_its_language_whoever_triggers_them(): void
    {
        $booking = $this->book();
        $this->type->update(['language' => 'de', 'title' => 'Neuer Titel']);
        // The control panel user is German, and so is the application.
        app()->setLocale('de');

        app(BookingService::class)->cancel($booking->refresh());

        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->locale === 'en' && $mail->hasTo('guest@example.com') && str_contains($mail->render(), 'Tuesday, December 8, 2026, 1:00 PM'));
        Mail::assertQueued(HostNotificationMail::class, fn ($mail) => $mail->locale === 'en');
        Mail::assertQueued(BookingCancelledMail::class, function ($mail): bool {
            $html = $mail->render();

            return $mail->locale === 'en' && $mail->hasTo('guest@example.com')
                && str_contains($html, 'Intro call was cancelled') && ! str_contains($html, 'abgesagt');
        });
    }

    public function test_reschedule_reminder_and_link_mails_use_the_language_of_the_booking(): void
    {
        $booking = $this->book();
        $this->type->update(['language' => 'de']);
        app()->setLocale('de');

        app(BookingService::class)->reschedule($booking->refresh(), CarbonImmutable::parse('2026-12-08T12:30:00Z'));
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->locale === 'en' && str_contains($mail->render(), 'Intro call was confirmed'));
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->locale === 'en');

        $moved = Booking::query()->latest('id')->first();
        $mailer = app(BookingMailer::class);
        $mailer->queue($moved, 'guest@example.com', new BookingReminderMail($moved, $this->type));
        Mail::assertQueued(BookingReminderMail::class, fn ($mail) => $mail->locale === 'en'
            && str_contains($mail->render(), 'Reminder for your appointment Intro call') && str_contains($mail->render(), 'Location: Main street 1'));

        $moved->forceFill(['meeting_url' => 'https://meet.example.com/x'])->save();
        $mailer->queue($moved, 'guest@example.com', new MeetingLinkMail($moved, $this->type, 'host@example.com'));
        Mail::assertQueued(MeetingLinkMail::class, fn ($mail) => $mail->locale === 'en' && str_contains($mail->render(), 'The link for your appointment'));

        $moved->forceFill(['meta' => ['conference' => ['error' => 'zoom_rejected']] + ($moved->meta ?? [])])->save();
        $mailer->queue($moved, 'host@example.com', new ConferenceFailedMail($moved, $this->type));
        Mail::assertQueued(ConferenceFailedMail::class, fn ($mail) => $mail->locale === 'en'
            && str_contains($mail->render(), 'Zoom refused the request') && ! str_contains($mail->render(), 'abgelehnt'));
    }

    public function test_a_german_type_sends_german_mails_while_the_application_is_english(): void
    {
        $german = EventType::create(['handle' => 'erst', 'title' => 'Erstgespräch', 'duration_minutes' => 30, 'language' => 'de']);
        app()->setLocale('en');
        $booking = $this->book($german);

        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->locale === 'de'
            && str_contains($mail->render(), 'Dienstag, 8. Dezember 2026, 13:00') && str_contains($mail->render(), 'bestätigt'));
        $this->assertSame('de', $booking->snapshotLanguage());
    }

    public function test_calendar_entries_are_written_in_the_language_of_the_booking(): void
    {
        $booking = $this->book(guest: ['answers' => []]);
        $this->type->update(['language' => 'de']);
        app()->setLocale('de');

        $details = (new BookingEventDetails)->forBooking($booking->refresh(), true);
        $this->assertSame('(request) Intro call with Maria', $details['summary']);
        $this->assertStringStartsWith('Guest: Maria (guest@example.com)', $details['description']);
    }

    // The control panel

    public function test_the_form_offers_the_shipped_languages_and_stores_a_choice_only_from_them(): void
    {
        config(['statamic.editions.pro' => true]);
        $role = Role::make('language-test')->addPermission('access cp')->addPermission('manage booking setup');
        $role->save();
        $user = User::make()->email('language@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);

        $json = (string) json_encode($this->getJson('/cp/booking/event-types/create')->assertOk()->json());
        $this->assertStringContainsString('"language"', $json);
        $this->assertStringContainsString('Deutsch', $json);
        $this->assertStringContainsString('English', $json);

        $data = [
            'title' => 'Call', 'handle' => 'call', 'location_type' => 'phone', 'location_value' => '', 'currency' => 'EUR',
            'duration_minutes' => 30, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'min_notice_minutes' => 0,
            'max_days_ahead' => 30, 'cancel_cutoff_hours' => 24, 'requires_confirmation' => false, 'active' => true,
        ];
        $this->postJson('/cp/booking/event-types', ['language' => 'fr'] + $data)->assertStatus(422)->assertJsonValidationErrors('language');
        $this->postJson('/cp/booking/event-types', ['language' => 'en'] + $data)->assertOk();
        $this->assertSame('en', EventType::query()->where('handle', 'call')->value('language'));

        $this->postJson('/cp/booking/event-types', ['language' => '', 'handle' => 'other', 'title' => 'Other'] + $data)->assertOk();
        $this->assertNull(EventType::query()->where('handle', 'other')->value('language'));
    }

    public function test_the_language_helper_accepts_only_shipped_languages(): void
    {
        $this->assertSame('de', Language::normalize('de-DE'));
        $this->assertSame('en', Language::normalize('EN_gb'));
        $this->assertNull(Language::normalize('fr'));
        $this->assertNull(Language::normalize('../x'));
        $this->assertNull(Language::normalize(['en']));
        $this->assertSame(['de' => 'Deutsch', 'en' => 'English'], array_intersect_key(Language::names(), ['de' => 1, 'en' => 1]));
        $this->assertSame('x', Language::within('en', fn () => app()->getLocale() === 'en' ? 'x' : 'y'));
        $this->assertSame('de', app()->getLocale());
    }
}
