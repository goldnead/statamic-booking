<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\ServiceProvider;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Antlers;
use Statamic\Statamic;

class CalendarTagTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native/';

    private const TAG = '{{ booking:calendar type="intro" locale="de-DE" class="custom" }}';

    private const VIEW_FIXTURES = __DIR__.'/../__fixtures__/views';

    private EventType $event;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        Statamic::pushWebRoutes(static fn () => Route::get('/!/calendar-test', static fn () => (string) Antlers::parse(self::TAG, [], true)));

        if ($this->name() === 'test_the_published_calendar_view_takes_precedence') {
            $app['config']->set('view.paths', [self::VIEW_FIXTURES]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        Schedule::current()->update(['weekly' => ['mon' => [['10:00', '11:00']]]]);
        $this->event = EventType::create([
            'handle' => 'intro',
            'title' => 'Introduction',
            'duration_minutes' => 30,
            'max_days_ahead' => 35,
            'questions' => [['handle' => 'topic', 'label' => 'Topic', 'type' => 'textarea', 'required' => true]],
        ]);
    }

    private function render(string $tag = self::TAG): string
    {
        return (string) Antlers::parse($tag, [], true);
    }

    public function test_calendar_renders_free_days_and_the_first_available_day_without_javascript(): void
    {
        $this->withSession(['_token' => 'test-calendar-token']);
        $html = $this->render();

        foreach ([
            'booking-calendar custom', '<caption', 'Dezember 2026</caption>',
            '<th scope="col" abbr="Montag">', 'aria-current="date"', 'aria-selected="true"',
            'aria-label="Montag, 7. Dezember 2026, 2 freie Zeiten"',
            '<span role="button" data-day="2026-12-08"', 'aria-disabled="true"', 'aria-live="polite"',
            'booking_month=2026-12&amp;booking_day=2026-12-07#booking-calendar-intro-1',
            'name="_token" value="test-calendar-token"', 'name="website" tabindex="-1"', 'name="answers[topic]"',
            'name="start" value="2026-12-07T09:00:00Z"', 'name="timezone" value="Europe/Berlin"',
        ] as $fragment) {
            $this->assertStringContainsString($fragment, $html);
        }
        $this->assertStringNotContainsString('booking_day=2026-12-08', $html);
        $this->assertStringNotContainsString('booking_month=2026-11', $html);
    }

    public function test_nothing_that_cannot_be_activated_claims_to_be_a_link(): void
    {
        $html = $this->render();

        // Not a single role="link" (days without times are disabled buttons, the pattern of date pickers) and no tab stop on a dead arrow.
        $this->assertStringNotContainsString('role="link"', $html);
        $this->assertStringContainsString('<span role="button" data-day="2026-12-08" aria-label="Dienstag, 8. Dezember 2026, ', $html);
        $this->assertStringNotContainsString('tabindex="0"', $html);
        // Previous month lies before today's month: no href, no label announced, out of the accessibility tree.
        $this->assertMatchesRegularExpression('/<a data-step="-1" aria-label="[^"]+"\s+aria-disabled="true" aria-hidden="true"\s*>/', $html);
        // The next month is linked and needs neither role nor tabindex.
        $this->assertMatchesRegularExpression('/<a data-step="1" aria-label="[^"]+"\s+href="[^"]+booking_month=2027-01/', $html);
        // A day with times stays a real link.
        $this->assertStringContainsString('<a data-day="2026-12-07" href=', $html);
        // The script draws days without times the same way (a source check: the file is hand-written, not built).
        $script = (string) file_get_contents(__DIR__.'/../../resources/dist-front/calendar.js');
        $this->assertStringNotContainsString("'link'", $script);
        $this->assertStringContainsString("day.role = 'button'", $script);
    }

    public function test_query_selects_a_day_and_navigation_stops_at_the_booking_horizon(): void
    {
        $this->get('/!/calendar-test?booking_month=2027-01&booking_day=2027-01-04&other=keep')
            ->assertOk()->assertSee('Januar 2027')->assertSee('name="start" value="2027-01-04T09:00:00Z"', false)
            ->assertSee('booking_month=2026-12')->assertSee('other=keep')->assertDontSee('booking_month=2027-02')
            ->assertDontSee('booking_day=2027-01-18');

        $this->get('/!/calendar-test?booking_month=2027-01')->assertOk()->assertSee('Wähle einen Tag mit freien Zeiten.')
            ->assertDontSee('name="start" value=', false);
    }

    public function test_invalid_parameters_fall_back_and_sunday_can_start_the_week(): void
    {
        foreach ([
            'booking_month[]=2027-01&booking_day[]=2026-12-08',
            'booking_month=2026-13&booking_day=2026-12-99',
            'booking_month=2027-02&booking_day=2026-12-08',
        ] as $query) {
            $this->get('/!/calendar-test?'.$query)->assertOk()->assertSee('Dezember 2026')
                ->assertSee('name="start" value="2026-12-07T09:00:00Z"', false);
        }

        $html = $this->render('{{ booking:calendar type="intro" locale="de-DE" month="2027-01" first_weekday="7" }}');
        $this->assertMatchesRegularExpression('/<thead><tr>\s*<th scope="col" abbr="Sonntag">/', $html);
        $this->assertStringContainsString('Januar 2027</caption>', $html);
    }

    public function test_dates_are_grouped_in_the_schedule_timezone_at_midnight(): void
    {
        Schedule::current()->update(['weekly' => ['tue' => [['00:00', '01:00']]]]);
        $html = $this->render();
        $this->assertStringContainsString('booking_day=2026-12-08', $html);
        $this->assertStringNotContainsString('booking_day=2026-12-07', $html);
        $this->assertStringContainsString('name="start" value="2026-12-07T23:00:00Z"', $html);
    }

    public function test_plain_form_restores_input_and_books_through_the_native_endpoint(): void
    {
        Mail::fake();
        $url = '/!/calendar-test?booking_month=2026-12&booking_day=2026-12-14';
        $input = [
            '_booking_calendar' => 'booking-calendar-intro-1',
            'start' => '2026-12-14T09:00:00Z',
            'name' => 'Maria',
            'email' => 'maria@example.com',
            'timezone' => 'Europe/Berlin',
            'website' => '',
        ];

        $this->from($url)->post(self::PREFIX.'intro/book', $input)
            ->assertRedirect($url.'#booking-calendar-intro-1')->assertSessionHasErrors('answers.topic');
        $message = session('errors')->first('answers.topic');
        $this->get($url)->assertOk()->assertSee('value="Maria"', false)
            ->assertSee('data-field-error="answers.topic"', false)
            ->assertSee($message)->assertSee('checked', false);

        $response = $this->from($url)->post(self::PREFIX.'intro/book', $input + ['answers' => ['topic' => 'Introduction']]);
        $response->assertRedirect();
        $this->assertStringContainsString(self::PREFIX.'manage/', $response->headers->get('Location'));
        $this->assertSame('Introduction', Booking::firstOrFail()->meta['answers']['topic']);
    }

    public function test_plain_form_conflict_returns_to_the_calendar_with_the_message_and_the_input(): void
    {
        Mail::fake();
        $url = '/!/calendar-test?booking_month=2026-12&booking_day=2026-12-14';
        $input = [
            '_booking_calendar' => 'booking-calendar-intro-1',
            'start' => '2026-12-14T09:00:00Z',
            'name' => 'Maria',
            'email' => 'maria@example.com',
            'timezone' => 'Europe/Berlin',
            'website' => '',
            'answers' => ['topic' => 'Introduction'],
        ];
        $this->from($url)->post(self::PREFIX.'intro/book', $input)->assertRedirect();

        $response = $this->from($url)->post(self::PREFIX.'intro/book', ['email' => 'other@example.com'] + $input);

        $response->assertRedirect($url.'#booking-calendar-intro-1')->assertSessionHasErrors('start');
        $this->get($url)->assertOk()->assertSee('value="Maria"', false)->assertSee(__('statamic-booking::native.slot_taken'));
    }

    public function test_invalid_event_type_is_hidden_and_logged_once(): void
    {
        $this->event->update(['active' => false]);
        Log::spy();
        $this->assertSame('', $this->render('{{ booking:calendar type="intro" }}{{ booking:calendar type="intro" }}'));
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_assets_have_the_expected_types_and_fit_the_size_budget(): void
    {
        foreach (['calendar.js' => 'text/javascript', 'calendar.css' => 'text/css'] as $file => $type) {
            $this->get(self::PREFIX.'assets/'.$file)->assertOk()->assertHeader('Content-Type', $type.'; charset=UTF-8');
        }

        // W2 front: picker.js 6000 -> 6500 and calendar.js 10000 -> 10500 for the seats note and the embed result event.
        foreach (['picker.js' => 6500, 'calendar.js' => 10500, 'calendar.css' => 5000] as $file => $limit) {
            $this->assertLessThan($limit, filesize(__DIR__.'/../../resources/dist-front/'.$file));
        }
    }

    public function test_layout_options_are_off_by_default(): void
    {
        $html = $this->render();

        $this->assertStringNotContainsString('booking-calendar__steps', $html);
        $this->assertStringNotContainsString('booking-calendar__intro', $html);
        $this->assertStringNotContainsString('booking-calendar--split', $html);
        $this->assertStringNotContainsString('booking-calendar--no-counts', $html);
        // The three parts of the flow are always there: days, times, details.
        foreach (['booking-calendar__days', 'booking-calendar__when', 'booking-calendar__details'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
    }

    public function test_steps_intro_and_counts_options(): void
    {
        $html = $this->render('{{ booking:calendar type="intro" locale="de-DE" steps="true" counts="false" intro="<h1>Such dir einen Termin.</h1>" }}');

        foreach (['day' => 'Tag wählen', 'time' => 'Uhrzeit wählen', 'details' => 'Deine Angaben'] as $stage => $label) {
            $this->assertMatchesRegularExpression('/<li data-stage="'.$stage.'"[^>]*>'.preg_quote($label, '/').'<svg/', $html);
        }
        $this->assertStringContainsString('<div class="booking-calendar__intro"><h1>Such dir einen Termin.</h1></div>', $html);
        $this->assertStringContainsString('booking-calendar--split', $html);
        $this->assertStringContainsString('booking-calendar--no-counts', $html);
    }

    public function test_step_ticks_follow_the_form_state(): void
    {
        $html = $this->render('{{ booking:calendar type="intro" locale="de-DE" steps="true" }}');

        // Server render: only the day step can be done (a selected day), time and details never.
        $this->assertDoesNotMatchRegularExpression('/data-stage="(time|details)"[^>]*data-done/', $html);
        $this->assertSame(
            str_contains($html, 'aria-selected="true"'),
            (bool) preg_match('/data-stage="day"\s+data-done/', $html),
        );

        // The script derives the ticks from the form on every change instead of setting them per click.
        $options = file_get_contents(__DIR__.'/../../resources/dist-front/booking-options.js');
        $this->assertStringContainsString('export function progress(calendar, form)', $options);
        $this->assertStringContainsString("form.addEventListener('input', update)", $options);
        $this->assertStringContainsString("form.addEventListener('change', update)", $options);
        $this->assertStringContainsString('checkValidity()', $options);
        // A day click counts at once (old times parked, aria-busy) and only the newest answer is rendered.
        $calendar = file_get_contents(__DIR__.'/../../resources/dist-front/calendar.js');
        $this->assertStringContainsString('export function pending(list, heading)', $options);
        $this->assertStringContainsString("list.setAttribute('aria-busy', 'true')", $calendar);
        $this->assertStringContainsString('if (booked || !anchor.href) return;', $calendar, 'the grid is never locked while data loads');
        $this->assertStringContainsString('pending(list, dateLabel(new Date(day)))', $calendar);
        $this->assertStringContainsString('if (run !== latest) return true;', $calendar);
        // Month steps (arrows, PageUp/PageDown) count from the month last requested, not from the one drawn so far.
        $this->assertStringContainsString('monthDate(wanted, +control.dataset.step)', $calendar);
        $this->assertStringContainsString("monthDate(wanted, event.key === 'PageUp' ? -1 : 1)", $calendar);
        $this->assertStringContainsString('[data-slot-list][aria-busy=true]', file_get_contents(__DIR__.'/../../resources/dist-front/calendar.css'));
        // Empty submit marks every invalid field with its own message; a valid field loses mark and message at once.
        $this->assertStringContainsString('export function checkForm(form, messages)', $options);
        $this->assertStringContainsString("field.removeAttribute('aria-invalid')", $options);
        // The messages travel as JSON in `data-messages`, so the umlaut is escaped there.
        $this->assertStringContainsString(trim(json_encode('Bitte stimm zu, damit ich dir den Termin bestätigen kann.'), '"'), html_entity_decode($html));
        $this->assertStringContainsString('Bitte gib deinen Namen an.', html_entity_decode($html));
        $this->assertStringContainsString('progress(calendar, form)', file_get_contents(__DIR__.'/../../resources/dist-front/calendar.js'));
    }

    public function test_times_are_grouped_by_part_of_the_day_without_javascript(): void
    {
        Schedule::current()->update(['weekly' => ['mon' => [['11:00', '11:30'], ['13:00', '13:30'], ['19:00', '19:30']]]]);
        $html = $this->render('{{ booking:calendar type="intro" locale="de-DE" }}');

        $this->assertStringContainsString('data-parts="Vormittag|Nachmittag|Abend"', $html);
        $this->assertMatchesRegularExpression('/<span data-part>Vormittag<\/span>.*?<span data-part>Nachmittag<\/span>.*?<span data-part>Abend<\/span>/s', $html);
        $this->assertSame(3, substr_count($html, '<span data-part>'));
    }

    public function test_the_published_calendar_view_takes_precedence(): void
    {
        $paths = ServiceProvider::pathsToPublish(ServiceProvider::class, 'statamic-booking-calendar');
        $destination = resource_path('views/vendor/statamic-booking/calendar.blade.php');
        $this->assertSame([$destination], array_values($paths));
        $this->assertSame(
            realpath(self::VIEW_FIXTURES.'/vendor/statamic-booking/calendar.blade.php'),
            realpath(app('view')->getFinder()->find('statamic-booking::calendar')),
        );
        $this->assertSame('Published calendar for intro', trim($this->render()));
    }
}
