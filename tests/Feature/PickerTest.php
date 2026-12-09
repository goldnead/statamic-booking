<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Statamic\Facades\Antlers;

class PickerTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native/';

    private EventType $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        Schedule::current()->update(['weekly' => ['mon' => [['10:00', '11:00']]]]);
        $this->event = EventType::create([
            'handle' => 'intro',
            'title' => 'Introduction',
            'duration_minutes' => 30,
            'questions' => [
                ['handle' => 'topic', 'label' => 'Topic', 'type' => 'textarea', 'required' => true],
                ['handle' => 'terms', 'label' => 'Terms', 'type' => 'checkbox'],
                ['handle' => 'contact', 'label' => 'Other address', 'type' => 'email'],
                ['handle' => 'source', 'label' => 'Source', 'type' => 'select', 'options' => ['Website']],
            ],
        ]);
    }

    private function render(string $tag = '{{ booking:picker type="intro" locale="de-DE" days="7" class="custom" }}'): string
    {
        return (string) Antlers::parse($tag, [], true);
    }

    public function test_picker_renders_a_native_form_with_localized_slots_and_questions(): void
    {
        $this->withSession(['_token' => 'test-picker-token']);
        $html = $this->render();

        foreach ([
            '<form method="post"', self::PREFIX.'intro/book', 'name="_token" value="test-picker-token"',
            'name="start" value="2026-12-07T09:00:00Z"', '<fieldset>', '<legend>', 'name="name"', 'name="email"',
            'name="answers[topic]"', 'name="answers[source]"', 'name="answers[terms]"', 'name="answers[contact]"',
            'class="booking-picker__trap" aria-hidden="true"', 'name="website" tabindex="-1" autocomplete="off"', 'name="timezone" value="Europe/Berlin"',
            'data-last="2026-12-13"', 'data-navigation hidden', 'data-day-list role="group"', 'data-slot-list', 'booking-picker custom', 'aria-live="polite"', '>Buchen</button>',
            'picker.js?v=', 'picker.css?v=',
        ] as $fragment) {
            $this->assertStringContainsString($fragment, $html);
        }
        $this->assertStringContainsString('type="radio"', $html);
    }

    public function test_picker_hides_inactive_event_types_and_logs_once(): void
    {
        $this->event->update(['active' => false]);
        Log::spy();

        $this->assertSame('', $this->render('{{ booking:picker type="intro" }}{{ booking:picker type="intro" }}'));
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_paid_and_confirmation_text_and_empty_state(): void
    {
        $this->event->update(['price_cents' => 2500, 'requires_confirmation' => true]);
        $html = $this->render();
        $this->assertStringContainsString('Weiter zur Zahlung', $html);
        $this->assertStringContainsString('25,00', $html);
        $this->assertStringContainsString('Du bekommst eine Bestätigung, sobald der Termin angenommen ist.', $html);

        Schedule::current()->update(['weekly' => []]);
        $html = $this->render();
        $this->assertStringContainsString('In den nächsten 7 Tagen sind keine Termine frei.', $html);
        $this->assertStringNotContainsString('type="radio"', $html);
    }

    public function test_picker_shows_the_check_email_notice_only_after_a_coaching_booking(): void
    {
        $this->assertStringContainsString('data-check-email="Gebucht. Den Link zum Verwalten schicken wir dir per E-Mail."', $this->render());
        $this->assertStringNotContainsString('role="status"', $this->render());

        $this->withSession(['statamic-booking' => ['check_email' => 'intro']]);
        $this->assertStringContainsString('<p role="status">Gebucht.', $this->render());

        $this->withSession(['statamic-booking' => ['check_email' => 'other']]);
        $this->assertStringNotContainsString('role="status"', $this->render());
    }

    public function test_frontend_assets_are_cacheable_and_the_script_is_small(): void
    {
        foreach (['picker.js' => 'text/javascript', 'picker.css' => 'text/css'] as $file => $type) {
            $response = $this->get(self::PREFIX.'assets/'.$file.'?v=1')->assertOk()
                ->assertHeader('Content-Type', $type.'; charset=UTF-8');
            $cache = $response->headers->get('Cache-Control');
            $this->assertStringContainsString('public', $cache);
            $this->assertStringContainsString('max-age=31536000', $cache);
            $this->assertStringContainsString('immutable', $cache);
        }
        // W2 front: 6000 -> 6500 for the seats note of a group appointment.
        $this->assertLessThan(6500, filesize(__DIR__.'/../../resources/dist-front/picker.js'));
        $this->assertSame(2, substr_count(file_get_contents(__DIR__.'/../../resources/dist-front/picker.js'), 'response.ok'));
    }

    public function test_plain_form_books_and_redirects_to_manage(): void
    {
        Mail::fake();
        $response = $this->post(self::PREFIX.'intro/book', [
            'start' => '2026-12-07T09:00:00Z',
            'name' => 'Maria',
            'email' => 'maria@example.com',
            'timezone' => 'Europe/Berlin',
            'answers' => ['topic' => 'Introduction', 'terms' => '1'],
            'website' => '',
        ]);

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringContainsString(self::PREFIX.'manage/', $location);
        $this->get($location)->assertOk();
        $this->assertSame('Introduction', Booking::firstOrFail()->meta['answers']['topic']);
    }
}
