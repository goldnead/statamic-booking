<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Http\Controllers\Native\PickerAssetController;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

class EmbedTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native/';

    private const PATH = self::PREFIX.'embed/intro';

    private const SUBMIT = self::PATH.'/submit';

    private const GUEST = ['name' => 'Maria', 'email' => 'maria@example.com', 'start' => '2026-12-08T10:00:00Z'];

    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'host@example.com']);
        Mail::fake();
        Http::preventStrayRequests();
        Schedule::current()->update(['weekly' => ['tue' => [['09:00', '17:00']]]]);
        $this->type = EventType::create(['handle' => 'intro', 'title' => 'Intro call', 'duration_minutes' => 30]);
    }

    public function test_embed_is_a_standalone_picker_for_active_event_types(): void
    {
        $this->get(route('statamic-booking.native.embed', 'intro').'?view=list')->assertOk()
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
            ->assertHeaderMissing('X-Frame-Options')
            ->assertHeaderMissing('Set-Cookie')
            ->assertSee('<!doctype html>', false)
            ->assertSee('<h1>Intro call</h1>', false)
            ->assertSee('picker.css?v=')
            ->assertSee('embed-frame.js?v=')
            ->assertSee('data-booking-picker')
            ->assertSee('2026-12-08T10:00:00Z');

        $this->get(self::PREFIX.'intro/days?month=2026-12')->assertOk()->assertHeaderMissing('Content-Security-Policy');
        $this->type->update(['active' => false]);
        $this->get(self::PATH)->assertNotFound();
        $this->get(self::PREFIX.'embed/unknown')->assertNotFound();
    }

    public function test_embed_accepts_only_origins_and_the_explicit_wildcard(): void
    {
        Log::spy();
        config(['statamic-booking.native.embed.allowed_origins' => [
            'https://partner.example', 'http://localhost:3000', 'http://[::1]:8080', '*',
            'https://evil.example; frame-ancestors *', "https://evil.example\r\nX-Evil: yes",
            'https://evil.example/path', 'javascript:alert(1)', 'https://evil.example:99999',
            'https://*.example.com', 'https://evil.example?q=1', 'https://evil.example#fragment',
            'https://username@evil.example', 'http://not_a_host.example', ' https://evil.example',
        ]]);
        $this->get(self::PATH)->assertOk()
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self' https://partner.example http://localhost:3000 http://[::1]:8080 *")
            ->assertHeaderMissing('X-Evil')->assertHeaderMissing('X-Frame-Options');
        Log::shouldHaveReceived('warning')->with('statamic-booking: invalid native embed origin ignored.')->times(11);
    }

    public function test_embed_and_availability_routes_support_overlapping_event_type_handles(): void
    {
        foreach (['days', 'slots', 'book', 'embed'] as $handle) {
            EventType::create(['handle' => $handle, 'title' => 'Type '.$handle, 'duration_minutes' => 30]);
            $this->get(route('statamic-booking.native.embed', $handle))->assertOk()->assertSee('Type '.$handle);
        }

        $this->getJson(self::PREFIX.'embed/slots?from=2026-12-08&to=2026-12-08')->assertOk()->assertJsonStructure(['slots'])
            ->assertHeaderMissing('Content-Security-Policy');
        $this->getJson(self::PREFIX.'embed/days?month=2026-12')->assertOk()->assertJsonStructure(['days'])
            ->assertHeaderMissing('Content-Security-Policy');
        $this->postJson(self::PREFIX.'embed/book', self::GUEST)->assertOk()->assertJsonPath('status', Booking::STATUS_BOOKED);
    }

    public function test_color_parameters_are_strict_and_pagination_preserves_valid_colors(): void
    {
        $this->get(self::PATH.'?accent=fa1&text=113355&bg=FAFBFC&parent=https%3A%2F%2Fpartner.example')->assertOk()
            ->assertSee('style="--booking-accent:#fa1;--booking-text:#113355;--booking-bg:#FAFBFC;"', false)
            ->assertSee('data-parent-origin="https://partner.example"', false)
            ->assertSee('booking_month=2027-01');
        $this->get(self::PATH.'?'.http_build_query([
            'accent' => 'abc;display:none', 'text' => ['000'], 'bg' => '#fff', 'parent' => 'https://partner.example/path',
        ]))->assertOk()->assertDontSee('--booking-')->assertDontSee('display:none')
            ->assertSee('data-parent-origin=""', false);
    }

    public function test_radius_font_and_title_parameters_are_strict_and_survive_pagination(): void
    {
        $this->get(self::PATH.'?radius=0&font=geist&title=0')->assertOk()
            ->assertSee('style="--booking-radius:0px;--booking-font:1rem/1.5 BookingGeist, system-ui, sans-serif;"', false)
            ->assertDontSee('<h1>', false)
            ->assertSee('radius=0')->assertSee('font=geist')->assertSee('title=0');
        $this->get(self::PATH.'?radius=24&font=system')->assertOk()
            ->assertSee('style="--booking-radius:24px;--booking-font:1rem/1.5 system-ui, sans-serif;"', false)
            ->assertSee('<h1>', false);
        foreach (['radius=25', 'radius=-1', 'radius=4px', 'radius=1e1', 'radius[]=4', 'radius=4%0A4', 'radius=%3Bx', 'font=Comic', 'font[]=geist', 'font=geist%3Bx', 'title=1', 'title=false'] as $bad) {
            $this->get(self::PATH.'?'.$bad)->assertOk()->assertDontSee('--booking-')->assertSee('<h1>', false)
                ->assertDontSee('radius=')->assertDontSee('font=')->assertDontSee('title=');
        }
    }

    public function test_the_bundled_font_is_served(): void
    {
        foreach (['geist-latin-wght-normal.woff2', 'geist-latin-ext-wght-normal.woff2'] as $name) {
            $this->get(self::PREFIX.'assets/'.$name)->assertOk()->assertHeader('Content-Type', 'font/woff2');
        }
        $this->get(self::PREFIX.'assets/picker.css')->assertOk();
    }

    public function test_scripts_are_cacheable_and_the_host_script_includes_localized_labels(): void
    {
        foreach (['embed.js', 'embed-frame.js'] as $name) {
            $asset = $this->get(self::PREFIX.'assets/'.$name)->assertOk()
                ->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');
            $this->assertSame('max-age=3600, public', $asset->headers->get('Cache-Control'));
            $this->assertNotEmpty($asset->headers->get('ETag'));
            $this->get(self::PREFIX.'assets/'.$name, ['If-None-Match' => $asset->headers->get('ETag')])->assertStatus(304);
        }
        $this->get(self::PREFIX.'assets/picker.js')->assertOk()
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
        $this->get(self::PREFIX.'assets/embed.js')->assertSee('StatamicBookingEmbed')
            ->assertSee('Close booking')->assertSee('Buchung schließen');
    }

    public function test_a_broken_script_answers_500_without_a_cache_header(): void
    {
        $original = PickerAssetController::$directory;
        try {
            foreach ([__DIR__.'/../__fixtures__/assets', __DIR__.'/../__fixtures__/missing'] as $directory) {
                PickerAssetController::$directory = $directory;
                $response = $this->get(self::PREFIX.'assets/embed.js')->assertStatus(500);
                $this->assertStringNotContainsString('immutable', (string) $response->headers->get('Cache-Control'));
                $this->assertStringNotContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));
            }
        } finally {
            PickerAssetController::$directory = $original;
        }
    }

    public function test_the_overlap_switch_varies_on_accept(): void
    {
        foreach (['embed', 'slots', 'days'] as $handle) {
            EventType::create(['handle' => $handle, 'title' => 'Type '.$handle, 'duration_minutes' => 30]);
        }

        $this->get(self::PREFIX.'embed/slots', ['Accept' => 'text/html'])->assertOk()->assertHeader('Vary', 'Accept');
        $this->getJson(self::PREFIX.'embed/slots?from=2026-12-08&to=2026-12-08')->assertOk()->assertHeader('Vary', 'Accept');
        $this->get(self::PREFIX.'embed/days', ['Accept' => 'text/html'])->assertOk()->assertHeader('Vary', 'Accept');
        $this->getJson(self::PREFIX.'embed/days?month=2026-12')->assertOk()->assertHeader('Vary', 'Accept');
    }

    public function test_host_script_only_forwards_http_redirects_and_the_frame_withholds_them_from_any_origin(): void
    {
        $host = (string) file_get_contents(__DIR__.'/../../resources/dist-front/embed.js');
        $this->assertStringContainsString("['http:', 'https:'].includes(url.protocol)", $host);
        $this->assertStringNotContainsString("typeof message.redirect === 'string'", $host);

        $frame = (string) file_get_contents(__DIR__.'/../../resources/dist-front/embed-frame.js');
        $this->assertStringContainsString("parentOrigin !== '*' && typeof result.redirect_url", $frame);
    }

    public function test_embed_posts_without_a_session_and_shows_confirmation_without_javascript(): void
    {
        $route = Route::getRoutes()->getByName('statamic-booking.native.embed.submit');
        $middleware = app('router')->gatherRouteMiddleware($route);
        $this->assertDoesNotMatchRegularExpression('/csrf|PreventRequestForgery|StartSession/i', implode(' ', $middleware));

        $proof = $this->proof();
        $page = $this->post(self::SUBMIT, self::GUEST + ['_embed_proof' => $proof], ['Sec-Fetch-Site' => 'cross-site'])
            ->assertOk()
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
            ->assertHeaderMissing('Set-Cookie')
            ->assertSee('Your appointment is booked.')
            ->assertDontSee('data-booking-picker');
        $this->assertMatchesRegularExpression('/href="[^"]+\/native\/manage\/[A-Za-z0-9]{40}" target="_blank" rel="noopener"/', $page->getContent());
        $this->assertSame(1, Booking::query()->count());
    }

    public function test_embed_validation_re_renders_the_form_without_cookies_and_json_calls_keep_the_contract(): void
    {
        $proof = $this->proof();
        $this->post(self::SUBMIT, ['_embed_proof' => $proof, 'name' => 'Maria', 'start' => self::GUEST['start']])
            ->assertUnprocessable()
            ->assertSee('data-field-error="email"', false)
            ->assertSee('value="Maria"', false)
            ->assertSee('data-booking-form')
            ->assertSee('The email field is required.');

        $this->postJson(self::SUBMIT, self::GUEST + ['_embed_proof' => $proof])->assertOk()
            ->assertJsonPath('status', Booking::STATUS_BOOKED)->assertJsonStructure(['manage_url']);
    }

    public function test_embed_offers_durations_and_books_the_chosen_one_with_the_redirect_kept_in_json(): void
    {
        $this->type->update(['redirect_url' => 'https://example.test/thanks', 'durations' => [
            ['minutes' => 30, 'price_cents' => null, 'label' => null],
            ['minutes' => 60, 'price_cents' => null, 'label' => 'Extended'],
        ]]);

        $this->get(self::PATH.'?booking_type=intro&booking_duration=60')->assertOk()
            ->assertSee('data-duration-form', false)
            ->assertSee('name="duration" value="60"', false)
            ->assertSee('Extended');
        $this->get(self::PATH.'?booking_type=intro&booking_duration=45')->assertOk()
            ->assertSee('name="duration" value="30"', false);

        $proof = $this->proof();
        $this->postJson(self::SUBMIT, self::GUEST + ['duration' => 60, '_embed_proof' => $proof])->assertOk()
            ->assertJsonPath('status', Booking::STATUS_BOOKED)
            ->assertJsonPath('redirect_url', fn ($url) => str_starts_with($url, 'https://example.test/thanks?'));
        $this->assertSame(60, Booking::query()->sole()->duration_minutes);
    }

    #[DataProvider('invalidProofs')]
    public function test_embed_post_requires_a_valid_proof(string $kind): void
    {
        $proof = match ($kind) {
            'expired' => $this->proof(),
            'wrong_type' => $this->proof(),
            default => 'invalid',
        };
        $path = self::SUBMIT;
        if ($kind === 'expired') {
            $this->travel(5)->hours();
        }
        if ($kind === 'wrong_type') {
            EventType::create(['handle' => 'other', 'title' => 'Other', 'duration_minutes' => 30]);
            $path = self::PREFIX.'embed/other/submit';
        }

        $this->postJson($path, self::GUEST + ($kind === 'missing' ? [] : ['_embed_proof' => $proof]))
            ->assertStatus(419);
        $this->assertSame(0, Booking::query()->count());
    }

    public function test_a_proof_expires_after_thirty_minutes(): void
    {
        $proof = $this->proof();
        $this->travel(29)->minutes();
        $this->postJson(self::SUBMIT, ['_embed_proof' => $proof, 'name' => 'M'])->assertStatus(422);
        $this->travel(2)->minutes();
        $this->postJson(self::SUBMIT, self::GUEST + ['_embed_proof' => $proof])->assertStatus(419);
        $this->assertSame(0, Booking::query()->count());
    }

    public function test_a_proof_without_the_purpose_prefix_is_rejected(): void
    {
        $legacy = Crypt::encryptString($this->type->id.':'.now()->addHour()->timestamp);
        $wrong = Crypt::encryptString('other:'.$this->type->id.':'.now()->addHour()->timestamp.':');

        foreach ([$legacy, $wrong] as $proof) {
            $this->postJson(self::SUBMIT, self::GUEST + ['_embed_proof' => $proof])->assertStatus(419);
        }
        $this->assertSame(0, Booking::query()->count());
    }

    public function test_a_proof_is_spent_by_a_booking_but_survives_failed_attempts(): void
    {
        $proof = $this->proof();
        $this->postJson(self::SUBMIT, ['_embed_proof' => $proof, 'name' => 'Maria'])->assertStatus(422);
        $this->postJson(self::SUBMIT, ['_embed_proof' => $proof, 'name' => 'Maria', 'email' => 'maria@example.com', 'start' => '2026-12-08T03:00:00Z'])
            ->assertStatus(409);
        $this->postJson(self::SUBMIT, self::GUEST + ['_embed_proof' => $proof])->assertOk();

        $this->postJson(self::SUBMIT, self::GUEST + ['_embed_proof' => $proof, 'email' => 'other@example.com'])->assertStatus(419);
        $this->assertSame(1, Booking::query()->count());
    }

    public static function invalidProofs(): array
    {
        return [['missing'], ['invalid'], ['expired'], ['wrong_type']];
    }

    private function proof(): string
    {
        $page = $this->get(self::PATH)->assertOk()->getContent();
        $this->assertStringNotContainsString('name="_token"', $page);
        $this->assertMatchesRegularExpression('/name="_embed_proof" value="([^"]+)"/', $page);
        preg_match('/name="_embed_proof" value="([^"]+)"/', $page, $matches);

        return $matches[1];
    }
}
