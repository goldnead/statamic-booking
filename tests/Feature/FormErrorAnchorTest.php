<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Models\SingleLink;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\CheckoutFailedException;
use Goldnead\StatamicBooking\Native\CheckoutRefusedException;
use Goldnead\StatamicBooking\Native\CoachingCreditCheckFailedException;
use Goldnead\StatamicBooking\Native\NoCoachingCreditException;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Native\TooManyOpenBookingsException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Facades\Antlers;
use Statamic\Statamic;

/**
 * Without JavaScript a failed submit redirects back. Every one of those redirects (validation, slot
 * taken, booking limit, coaching, checkout) carries the id of the calendar or picker the guest used
 * as its fragment, so the browser lands at the form and its messages instead of at the page top.
 */
class FormErrorAnchorTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native/intro';

    private const PAGE = '/!/anchor-test';

    private const GUEST = ['start' => '2026-12-08T10:00:00Z', 'name' => 'Maria', 'email' => 'guest@example.com'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        Statamic::pushWebRoutes(static fn () => Route::get(self::PAGE, static fn () => (string) Antlers::parse(
            '{{ booking:picker type="intro" locale="en" }}{{ booking:calendar type="intro" locale="en" }}', [], true,
        )));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        Schedule::current()->update(['timezone' => 'UTC', 'weekly' => ['tue' => [['10:00', '11:30']]]]);
        EventType::create(['handle' => 'intro', 'title' => 'Intro', 'duration_minutes' => 30]);
        Http::preventStrayRequests();
        Mail::fake();
    }

    /** @return iterable<string, array{string, string}> */
    public static function forms(): iterable
    {
        yield 'calendar' => ['_booking_calendar', 'booking-calendar-intro-1'];
        yield 'picker' => ['_booking_picker', 'booking-picker-intro-1'];
    }

    #[DataProvider('forms')]
    public function test_validation_errors_return_to_the_form(string $field, string $id): void
    {
        $this->from(self::PAGE)->post(self::PREFIX.'/book', [$field => $id, 'start' => self::GUEST['start']])
            ->assertRedirect(url(self::PAGE).'#'.$id)->assertSessionHasErrors(['name', 'email']);
    }

    #[DataProvider('forms')]
    public function test_validation_errors_without_any_form_id_keep_the_plain_redirect(string $field, string $id): void
    {
        $this->from(self::PAGE)->post(self::PREFIX.'/book', ['start' => self::GUEST['start']])
            ->assertRedirect(url(self::PAGE))->assertSessionHasErrors(['name', 'email']);
        // An id this package would never render is not taken over (no injection through the fragment).
        $this->from(self::PAGE)->post(self::PREFIX.'/book', [$field => 'x" onload="y', 'start' => self::GUEST['start']])
            ->assertRedirect(url(self::PAGE));
    }

    #[DataProvider('forms')]
    public function test_a_taken_slot_returns_to_the_form(string $field, string $id): void
    {
        $this->from(self::PAGE)->post(self::PREFIX.'/book', self::GUEST + [$field => $id])->assertRedirect();
        $this->from(self::PAGE)->post(self::PREFIX.'/book', self::GUEST + [$field => $id, 'email' => 'other@example.com'])
            ->assertRedirect(url(self::PAGE).'#'.$id)->assertSessionHasErrors(['start']);
    }

    /** @return iterable<string, array{\Throwable, string}> */
    public static function failures(): iterable
    {
        yield 'limit' => [new TooManyOpenBookingsException, 'email'];
        yield 'no coaching credit' => [new NoCoachingCreditException, 'email'];
        yield 'coaching unreachable' => [new CoachingCreditCheckFailedException, 'start'];
        yield 'checkout refused' => [new CheckoutRefusedException('No.'), 'start'];
        yield 'checkout failed' => [new CheckoutFailedException('Down.'), 'start'];
        yield 'slot taken (service)' => [new SlotTakenException, 'start'];
    }

    #[DataProvider('failures')]
    public function test_every_failure_of_the_booking_service_returns_to_the_form(\Throwable $failure, string $errorKey): void
    {
        $this->mock(BookingService::class)->shouldReceive('book')->andThrow($failure);

        foreach (['_booking_calendar' => 'booking-calendar-intro-1', '_booking_picker' => 'booking-picker-intro-1'] as $field => $id) {
            $this->from(self::PAGE)->post(self::PREFIX.'/book', self::GUEST + [$field => $id])
                ->assertRedirect(url(self::PAGE).'#'.$id)->assertSessionHasErrors([$errorKey]);
        }
    }

    public function test_a_single_link_form_returns_to_its_own_page_with_the_fragment(): void
    {
        $link = SingleLink::issue(EventType::query()->sole()->id);
        $once = route('statamic-booking.native.once', ['token' => $link->token]);
        $id = 'booking-picker-intro-1';

        // Validation fails before the service is asked; the mock only answers the second request.
        $this->mock(BookingService::class)->shouldReceive('book')->andThrow(new SlotTakenException);
        $this->from($once)->post(self::PREFIX.'/book', ['once' => $link->token, '_booking_picker' => $id, 'start' => 'nonsense'])
            ->assertRedirect($once.'#'.$id)->assertSessionHasErrors(['start']);

        $link2 = SingleLink::issue(EventType::query()->sole()->id);
        $this->from($once)->post(self::PREFIX.'/book', self::GUEST + ['once' => $link2->token, '_booking_picker' => $id])
            ->assertRedirect(route('statamic-booking.native.once', ['token' => $link2->token]).'#'.$id)
            ->assertSessionHasErrors(['start']);
    }

    public function test_json_clients_get_no_redirect_and_the_error_areas_are_alerts(): void
    {
        $this->postJson(self::PREFIX.'/book', ['_booking_calendar' => 'booking-calendar-intro-1', 'start' => self::GUEST['start']])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'email']);

        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('name="_booking_picker" value="booking-picker-intro-1"', $html);
        $this->assertStringContainsString('name="_booking_calendar" value="booking-calendar-intro-1"', $html);
        $this->assertSame(0, preg_match('/<p [^>]*data-field-error(?![^>]*role="alert")[^>]*>/', $html), 'every error paragraph is an alert');
        $this->assertGreaterThanOrEqual(6, substr_count($html, 'data-field-error'));
    }
}
