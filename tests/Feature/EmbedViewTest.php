<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Facades\Antlers;

/**
 * W2 front: the embed shows the month calendar (default) or the list (`?view=list`), and a group
 * appointment names the seats that are left at every time.
 */
class EmbedViewTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native/';

    private EventType $single;

    private EventType $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'host@example.com']);
        Mail::fake();
        Schedule::current()->update(['timezone' => 'UTC', 'weekly' => ['tue' => [['09:00', '11:00']]]]);
        $this->single = EventType::create(['handle' => 'intro', 'title' => 'Intro call', 'duration_minutes' => 60, 'slot_interval_minutes' => 60]);
        $this->group = EventType::create([
            'handle' => 'chorprobe', 'title' => 'Chorprobe', 'kind' => EventType::KIND_GROUP, 'capacity' => 5,
            'duration_minutes' => 60, 'slot_interval_minutes' => 60, 'location_value' => 'https://meeting.example.com',
        ]);
    }

    private function bookSeats(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            DB::transaction(fn () => app(BookingService::class)->book($this->group->fresh(), CarbonImmutable::parse('2026-12-08T10:00:00Z'), [
                'name' => 'Gast '.$i, 'email' => "gast{$i}@example.com", 'timezone' => 'UTC',
            ]));
        }
    }

    public function test_the_embed_defaults_to_the_month_calendar(): void
    {
        $this->get(self::PREFIX.'embed/intro')->assertOk()
            ->assertSee('data-booking-calendar', false)
            ->assertSee('data-booking-form', false)
            ->assertSee('calendar.js?v=')
            ->assertSee('calendar.css?v=')
            ->assertSee('picker.css?v=')
            ->assertSee('embed-frame.js?v=')
            ->assertSee('name="_embed_proof"', false)
            ->assertSee('/embed/intro/submit?booking_day=2026-12-08&amp;booking_month=2026-12', false)
            ->assertSee('name="start" value="2026-12-08T09:00:00Z"', false)
            ->assertDontSee('name="_token"', false)
            ->assertDontSee('data-booking-picker', false)
            ->assertHeaderMissing('Set-Cookie');
    }

    public function test_view_list_shows_the_list_and_keeps_it_when_paging(): void
    {
        $this->get(self::PREFIX.'embed/intro?view=list')->assertOk()
            ->assertSee('data-booking-picker', false)
            ->assertDontSee('data-booking-calendar', false)
            ->assertSee('view=list&amp;booking_month=2027-01', false)
            ->assertSee('/embed/intro/submit?view=list&amp;booking_month=2026-12', false);
    }

    public function test_an_unknown_view_falls_back_to_the_calendar(): void
    {
        foreach (['?view=grid', '?view=', '?view[]=list', '?view=LIST'] as $query) {
            $this->get(self::PREFIX.'embed/intro'.$query)->assertOk()
                ->assertSee('data-booking-calendar', false)
                ->assertDontSee('data-booking-picker', false);
        }
    }

    public function test_the_calendar_embed_books_with_the_proof_and_without_a_session(): void
    {
        $page = $this->get(self::PREFIX.'embed/intro')->assertOk()->getContent();
        preg_match('/name="_embed_proof" value="([^"]+)"/', $page, $proof);

        $this->postJson(self::PREFIX.'embed/intro/submit', [
            '_embed_proof' => $proof[1], 'name' => 'Maria', 'email' => 'maria@example.com', 'start' => '2026-12-08T09:00:00Z', 'timezone' => 'Europe/Berlin',
        ])->assertOk()->assertJsonPath('status', Booking::STATUS_BOOKED);
        $this->assertSame(1, Booking::query()->count());
    }

    public function test_the_calendar_embed_re_renders_the_form_with_the_guest_input_on_a_failed_submit(): void
    {
        $page = $this->get(self::PREFIX.'embed/intro')->getContent();
        preg_match('/name="_embed_proof" value="([^"]+)"/', $page, $proof);

        $this->post(self::PREFIX.'embed/intro/submit?booking_month=2026-12&booking_day=2026-12-08', [
            '_embed_proof' => $proof[1], 'name' => 'Maria', 'start' => '2026-12-08T09:00:00Z',
        ])->assertUnprocessable()
            ->assertSee('data-booking-form', false)
            ->assertSee('value="Maria"', false)
            ->assertSee('data-field-error="email"', false)
            ->assertSee('The email field is required.');
    }

    /** @return list<array{string}> */
    public static function views(): array
    {
        return [['calendar'], ['list']];
    }

    #[DataProvider('views')]
    public function test_the_duration_form_after_a_failed_submit_without_javascript_points_at_the_page_not_at_submit(string $view): void
    {
        $this->single->update(['durations' => [
            ['minutes' => 60, 'price_cents' => null, 'label' => null],
            ['minutes' => 30, 'price_cents' => null, 'label' => 'Short'],
        ]]);
        $query = $view === 'list' ? '?view=list' : '';
        $page = $this->get(self::PREFIX.'embed/intro'.$query)->getContent();
        preg_match('/name="_embed_proof" value="([^"]+)"/', $page, $proof);

        $response = $this->post(self::PREFIX.'embed/intro/submit'.($query === '' ? '?booking_month=2026-12' : $query.'&booking_month=2026-12'), [
            '_embed_proof' => $proof[1], 'name' => 'Maria', 'email' => 'maria@example.com', 'start' => 'nonsense',
        ])->assertUnprocessable()->assertSee('data-duration-form', false);

        preg_match('/<form method="get".*?<\/form>/s', $response->getContent(), $form);
        $this->assertNotEmpty($form, 'the duration form is on the page');
        $this->assertStringNotContainsString('/submit', $form[0], 'a GET to /submit would be a 405');
        $this->assertStringContainsString('/embed/intro#', $form[0]);
        // A GET form puts every field into the address bar: what the guest typed and the proof must stay out of it.
        $this->assertStringNotContainsString('maria@example.com', $form[0]);
        $this->assertStringNotContainsString('_embed_proof', $form[0]);
        $this->assertStringNotContainsString('name="start"', $form[0]);
    }

    public function test_the_embed_script_passes_the_view_and_the_frame_listens_in_both_views(): void
    {
        $script = (string) file_get_contents(__DIR__.'/../../resources/dist-front/embed.js');
        $this->assertStringContainsString("source.searchParams.set('view', view)", $script);
        $this->assertStringContainsString('view: dataset.view', $script);
        $this->get(self::PREFIX.'assets/embed.js')->assertSee("searchParams.set('view'", false);

        $frame = (string) file_get_contents(__DIR__.'/../../resources/dist-front/embed-frame.js');
        $this->assertStringContainsString('[data-booking-picker], [data-booking-form]', $frame);
    }

    public function test_the_calendar_embed_offers_durations_and_keeps_the_view(): void
    {
        $this->single->update(['durations' => [
            ['minutes' => 60, 'price_cents' => null, 'label' => null],
            ['minutes' => 30, 'price_cents' => null, 'label' => 'Short'],
        ]]);

        $this->get(self::PREFIX.'embed/intro?booking_type=intro&booking_duration=30')->assertOk()
            ->assertSee('data-duration-form', false)
            ->assertSee('name="duration" value="30"', false)
            ->assertSee('data-booking-calendar', false)
            ->assertSee('data-guest-zone', false)
            ->assertSee('Short');
    }

    public function test_a_group_shows_the_seats_left_at_every_time_in_the_picker_and_the_calendar(): void
    {
        $this->bookSeats(3);

        $list = (string) Antlers::parse('{{ booking:picker type="chorprobe" locale="en" days="7" }}', [], true);
        $this->assertStringContainsString('<small data-seats>2 spots left</small>', $list);
        $this->assertStringContainsString('<small data-seats>5 spots left</small>', $list);
        $this->assertStringContainsString('data-seats="2"', $list);
        $this->assertStringContainsString('data-seats-one="1 spot left"', $list);
        $this->assertStringContainsString('data-seats-many=":count spots left"', $list);

        $calendar = (string) Antlers::parse('{{ booking:calendar type="chorprobe" locale="de" }}', [], true);
        $this->assertStringContainsString('<small data-seats>noch 2 Plätze</small>', $calendar);
        $this->assertStringContainsString('<small data-seats>noch 5 Plätze</small>', $calendar);
        $this->assertStringContainsString('data-seats-one="noch 1 Platz"', $calendar);

    }

    public function test_a_full_session_is_no_time_any_more(): void
    {
        $this->bookSeats(5);

        $this->assertStringNotContainsString('value="2026-12-08T10:00:00Z"', (string) Antlers::parse('{{ booking:picker type="chorprobe" days="7" }}', [], true));
    }

    public function test_one_seat_left_uses_the_singular_form_in_both_languages(): void
    {
        $this->bookSeats(4);

        $this->assertStringContainsString('<small data-seats>1 spot left</small>', (string) Antlers::parse('{{ booking:picker type="chorprobe" locale="en" days="7" }}', [], true));
        $this->assertStringContainsString('<small data-seats>noch 1 Platz</small>', (string) Antlers::parse('{{ booking:calendar type="chorprobe" locale="de" }}', [], true));
    }

    public function test_the_embed_calendar_and_list_show_the_seats_of_a_group(): void
    {
        $this->bookSeats(3);
        $this->group->update(['language' => 'de']);

        $this->get(self::PREFIX.'embed/chorprobe')->assertOk()->assertSee('noch 2 Plätze')->assertSee('noch 5 Plätze');
        $this->get(self::PREFIX.'embed/chorprobe?view=list')->assertOk()->assertSee('noch 2 Plätze')->assertSee('noch 5 Plätze');
    }

    public function test_a_single_appointment_shows_no_seats_and_renders_without_seat_markup(): void
    {
        foreach ([
            (string) Antlers::parse('{{ booking:picker type="intro" days="7" }}', [], true),
            (string) Antlers::parse('{{ booking:calendar type="intro" }}', [], true),
            $this->get(self::PREFIX.'embed/intro')->getContent(),
            $this->get(self::PREFIX.'embed/intro?view=list')->getContent(),
        ] as $html) {
            $this->assertStringContainsString('2026-12-08T09:00:00Z', $html);
            $this->assertStringNotContainsString('data-seats', $html);
            $this->assertStringNotContainsString('spot', $html);
            $this->assertStringNotContainsString('Plätze', $html);
        }

        $this->getJson(self::PREFIX.'intro/slots?from=2026-12-08&to=2026-12-08')->assertOk()->assertJsonMissingPath('slots.0.seats_left');
    }

    public function test_the_scripts_read_the_seats_from_the_slots_answer(): void
    {
        $options = (string) file_get_contents(__DIR__.'/../../resources/dist-front/booking-options.js');
        $this->assertStringContainsString('slot.seats_left', $options);
        foreach (['picker.js', 'calendar.js'] as $file) {
            $script = (string) file_get_contents(__DIR__.'/../../resources/dist-front/'.$file);
            $this->assertStringContainsString('seatsOf(slots)', $script);
            $this->assertStringContainsString('seatNote(data,', $script);
        }
        $this->getJson(self::PREFIX.'chorprobe/slots?from=2026-12-08&to=2026-12-08')->assertOk()->assertJsonPath('slots.0.seats_left', 5);
    }
}
