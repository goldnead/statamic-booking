<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRequested;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Models\SingleLink;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\CancelNotAllowedException;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Goldnead\StatamicBooking\Tests\Fakes\BookingCatalogue;
use Goldnead\StatamicBooking\Tests\Fakes\BookingCheckout;
use Goldnead\StatamicBooking\Tests\Fakes\BookingPayment;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class PaidBookingTest extends TestCase
{
    // Legt die Tabelle `payments` von Hand an.
    protected bool $changesSchema = true;

    private const PREFIX = '/!/statamic-booking/native/';

    private const START = '2026-12-08T10:00:00Z';

    private const GUEST = ['name' => 'Maria', 'email' => 'maria@example.com'];

    private EventType $type;

    private BookingCheckout $checkout;

    protected function setUp(): void
    {
        require_once __DIR__.'/../Fakes/payments.php';

        parent::setUp();

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
            $table->json('meta');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
        $this->restartTransaction();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'host@example.com', 'mail.default' => 'array']);
        Schedule::current()->update(['weekly' => ['tue' => [['09:00', '17:00']]]]);
        $this->type = EventType::create([
            'handle' => 'beratung',
            'title' => 'Erstgespräch',
            'duration_minutes' => 30,
            'price_cents' => 2500,
        ]);
        $this->checkout = new BookingCheckout;
        $this->app->instance('Goldnead\StatamicPayments\Support\Checkout', $this->checkout);
        Mail::fake();
        Event::fake([BookingMade::class, BookingRequested::class, BookingCancelled::class]);
    }

    public function test_catalogue_resolves_and_lists_only_active_priced_types(): void
    {
        $product = (BookingCatalogue::$resolve)('booking.beratung');
        $this->assertSame([
            'handle' => 'booking.beratung', 'name' => 'Erstgespräch', 'amount_cent' => 2500, 'currency' => 'EUR',
        ], $product);
        $this->assertSame(['booking.beratung' => $product], (BookingCatalogue::$all)());
        $this->assertNull((BookingCatalogue::$resolve)('other.beratung'));

        $this->type->update(['active' => false]);
        $this->assertNull((BookingCatalogue::$resolve)('booking.beratung'));
        $this->assertSame([], (BookingCatalogue::$all)());

        $this->type->update(['active' => true, 'price_cents' => null]);
        $this->assertNull((BookingCatalogue::$resolve)('booking.beratung'));
        $this->assertSame([], (BookingCatalogue::$all)());
    }

    public function test_checkout_holds_then_payment_confirms_once_with_original_manage_link(): void
    {
        $this->postJson(self::PREFIX.'beratung/book', self::GUEST + ['start' => self::START])->assertOk()
            ->assertExactJson(['status' => 'held', 'checkout_url' => 'https://payments.example.com/checkout']);
        $booking = Booking::firstOrFail();
        $manageUrl = $this->checkout->arguments[2];
        $this->assertSame([
            'booking.beratung', ['email' => 'maria@example.com', 'name' => 'Maria'], $manageUrl, null,
            ['meta' => ['booking_external_id' => $booking->external_id]],
        ], $this->checkout->arguments);
        $this->assertSame('held', $booking->status);
        $this->assertSame('2026-12-07 08:15:00', $booking->hold_expires_at->toDateTimeString());
        $this->postJson(self::PREFIX.'beratung/book', self::GUEST + ['start' => self::START])->assertConflict();
        Event::assertNotDispatched(BookingMade::class);
        Mail::assertNothingQueued();

        $payment = $this->payment($booking);
        $this->paymentEvent('PaymentPaid', $payment);
        $this->paymentEvent('PaymentPaid', $payment);

        $this->assertSame('booked', $booking->refresh()->status);
        $this->assertNull($booking->hold_expires_at);
        $this->assertSame($payment->getKey(), $booking->meta['payment_id']);
        $this->assertArrayNotHasKey('checkout_manage_token', $booking->meta);
        Event::assertDispatchedTimes(BookingMade::class, 1);
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->manageUrl === $manageUrl);
        Mail::assertQueuedCount(2);

        $this->paymentEvent('PaymentRefunded', $payment, false);
        $this->assertArrayNotHasKey('refunded', $booking->refresh()->meta);
        $this->paymentEvent('PaymentRefunded', $payment, true);
        $this->assertTrue($booking->refresh()->meta['refunded']);
        $this->assertSame('booked', $booking->status);
    }

    public function test_paid_request_and_guest_cancellation_notify_host_about_refund(): void
    {
        $this->type->update(['requires_confirmation' => true]);
        $this->post(self::PREFIX.'beratung/book', self::GUEST + ['start' => self::START])
            ->assertRedirect('https://payments.example.com/checkout');

        $booking = Booking::firstOrFail();
        $this->paymentEvent('PaymentPaid', $this->payment($booking));
        $this->assertSame('requested', $booking->refresh()->status);
        Event::assertDispatchedTimes(BookingRequested::class, 1);
        Event::assertNotDispatched(BookingMade::class);

        app(BookingService::class)->cancel($booking);
        $this->assertTrue($booking->refresh()->meta['refund_due']);
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->hasTo('host@example.com') && $mail->refundDue);
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->hasTo('maria@example.com') && ! $mail->refundDue);
    }

    public function test_refused_checkout_releases_hold_and_shows_provider_refusal(): void
    {
        $this->checkout->refuse = true;
        $this->postJson(self::PREFIX.'beratung/book', self::GUEST + ['start' => self::START])->assertUnprocessable()
            ->assertJsonPath('errors.start.0', 'Checkout refused for this buyer.');
        $booking = Booking::firstOrFail();
        $this->assertSame('expired', $booking->status);
        $this->assertNull($booking->cancelled_at);
        $this->assertSame('checkout_refused', $booking->meta['reason']);
        $this->assertNull($booking->hold_expires_at);
        Mail::assertNothingQueued();
        Event::assertNotDispatched(BookingCancelled::class);
        Event::assertNotDispatched(BookingMade::class);
    }

    public function test_failure_and_abandonment_release_holds_without_announcing_cancellations(): void
    {
        foreach (['PaymentFailed' => 'payment_failed', 'CheckoutAbandoned' => 'checkout_abandoned'] as $event => $reason) {
            $booking = $this->reserve();
            $this->paymentEvent($event, $this->payment($booking, 'open'));
            $this->assertSame('expired', $booking->refresh()->status);
            $this->assertNull($booking->cancelled_at);
            $this->assertSame($reason, $booking->meta['reason']);
        }

        Mail::assertNothingQueued();
        Event::assertNotDispatched(BookingCancelled::class);
    }

    public function test_a_paid_single_use_link_reopens_when_its_unpaid_hold_is_released(): void
    {
        $link = SingleLink::issue($this->type->id);
        $url = self::PREFIX.'once/'.$link->token;
        $post = fn () => $this->postJson(self::PREFIX.'beratung/book', self::GUEST + ['start' => self::START, 'once' => $link->token]);
        $post()->assertOk()->assertJsonPath('status', Booking::STATUS_HELD);
        $this->get($url)->assertGone();
        $first = Booking::query()->sole();

        $this->assertTrue(app(BookingService::class)->releaseHold($first->external_id, 'checkout_abandoned'));
        $this->assertNull($link->refresh()->used_at);
        $this->assertNull($link->booking_external_id);
        $this->get($url)->assertOk();

        $post()->assertOk()->assertJsonPath('status', Booking::STATUS_HELD);
        $second = Booking::query()->where('status', Booking::STATUS_HELD)->sole();
        $this->assertSame($second->external_id, $link->refresh()->booking_external_id);
        $this->assertFalse(app(BookingService::class)->releaseHold($first->external_id, 'checkout_abandoned'));
        $this->get($url)->assertGone();
    }

    public function test_release_command_spares_paid_and_unexpired_holds_and_late_payment_can_conflict(): void
    {
        $this->type->update(['requires_confirmation' => true]);
        $expired = $this->reserve();
        $paid = $this->reserve('2026-12-08T11:00:00Z');
        $this->payment($paid);
        $this->travel(15)->minutes();
        $unexpired = $this->reserve('2026-12-08T12:00:00Z');

        $this->artisan('statamic:booking:release-holds')->assertSuccessful();
        $this->assertSame('expired', $expired->refresh()->status);
        $this->assertSame('hold_expired', $expired->meta['reason']);
        $this->assertSame('held', $paid->refresh()->status);
        $this->assertSame('held', $unexpired->refresh()->status);
        Mail::assertNothingQueued();
        Event::assertNotDispatched(BookingCancelled::class);

        $this->type->update(['price_cents' => null, 'requires_confirmation' => false]);
        $this->reserve();
        $this->type->update(['requires_confirmation' => true]);
        Log::spy();
        $this->paymentEvent('PaymentPaid', $this->payment($expired));

        $this->assertSame('booked', $expired->refresh()->status);
        $this->assertNull($expired->cancelled_at);
        $this->assertTrue($expired->meta['conflict']);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_late_payment_for_free_slot_books_without_conflict(): void
    {
        $booking = $this->reserve();
        $this->travel(16)->minutes();
        $this->paymentEvent('PaymentPaid', $this->payment($booking));
        $this->assertSame('booked', $booking->refresh()->status);
        $this->assertArrayNotHasKey('conflict', $booking->meta);
    }

    public function test_manage_shows_payment_progress_then_failure_in_german(): void
    {
        app()->setLocale('de');
        $booking = $this->reserve();
        $url = $this->checkout->arguments[2];
        $this->get($url)->assertOk()
            ->assertSee('Zahlung wird bestätigt')
            ->assertSee('Deine Zahlung wird gerade bestätigt. Diese Seite aktualisiert sich in ein paar Sekunden.')
            ->assertSee('<meta http-equiv="refresh" content="5">', false)
            ->assertDontSee('Dieser Termin kann nicht mehr geändert werden.');

        // An installation upgrading from the previous release can still have this state.
        $booking->update(['status' => 'cancelled', 'cancelled_at' => now(), 'meta' => ['reason' => 'payment_failed']]);
        $this->get($url)->assertOk()
            ->assertSee('Die Zahlung ist nicht durchgegangen, der Termin ist nicht gebucht.')
            ->assertDontSee('Abgesagt')
            ->assertDontSee('http-equiv="refresh"', false);

        $booking->update(['status' => 'expired', 'cancelled_at' => null]);
        $this->get($url)->assertOk()
            ->assertSee('Die Zahlung ist nicht durchgegangen, der Termin ist nicht gebucht.')
            ->assertDontSee('http-equiv="refresh"', false);
    }

    public function test_checkout_failure_releases_slot_and_returns_retriable_json_and_form_errors(): void
    {
        app()->setLocale('de');
        $message = 'Die Zahlung konnte gerade nicht gestartet werden. Bitte versuch es gleich nochmal.';
        $this->checkout->failure = new \RuntimeException('Gateway unavailable.');
        $this->postJson(self::PREFIX.'beratung/book', self::GUEST + ['start' => self::START])
            ->assertStatus(502)->assertExactJson(['message' => $message]);
        $booking = Booking::firstOrFail();
        $this->assertSame('expired', $booking->status);
        $this->assertSame('checkout_failed', $booking->meta['reason']);
        $this->assertNull($booking->hold_expires_at);

        $this->from('/book')->post(self::PREFIX.'beratung/book', self::GUEST + ['start' => self::START])
            ->assertRedirect('/book')->assertSessionHasErrors(['start' => $message]);
        $this->checkout->failure = null;
        $this->postJson(self::PREFIX.'beratung/book', self::GUEST + ['start' => self::START])->assertOk();
    }

    public function test_past_payment_books_even_when_confirmation_is_required_and_warns_host(): void
    {
        $this->type->update(['requires_confirmation' => true]);
        $booking = $this->reserve();
        $this->travelTo(CarbonImmutable::parse(self::START)->addMinute());
        Log::spy();
        $this->paymentEvent('PaymentPaid', $this->payment($booking));

        $this->assertSame('booked', $booking->refresh()->status);
        $this->assertSame('past', $booking->meta['conflict']);
        Log::shouldHaveReceived('warning')->once();
        Mail::assertQueued(HostNotificationMail::class, fn ($mail) => $mail->hasTo('host@example.com')
            && str_contains($mail->render(), 'in the past'));
        Event::assertDispatchedTimes(BookingMade::class, 1);
    }

    public function test_duplicate_payment_warns_host_and_records_each_extra_payment_once(): void
    {
        $booking = $this->reserve();
        $first = $this->payment($booking);
        $extra = $this->payment($booking);
        $this->paymentEvent('PaymentPaid', $first);
        Log::spy();
        $this->paymentEvent('PaymentPaid', $extra);
        $this->paymentEvent('PaymentPaid', $extra);

        $this->assertSame($first->getKey(), $booking->refresh()->meta['payment_id']);
        $this->assertSame([$extra->getKey()], $booking->meta['duplicate_payment_ids'] ?? null);
        Log::shouldHaveReceived('warning')->once();
        Mail::assertQueued(HostNotificationMail::class, fn ($mail) => $mail->hasTo('host@example.com')
            && str_contains($mail->render(), 'paid twice'));
        Mail::assertQueuedCount(3);
        Event::assertDispatchedTimes(BookingMade::class, 1);
    }

    public function test_paid_rejection_mentions_refund_to_guest_and_host(): void
    {
        app()->setLocale('de');
        $this->type->update(['requires_confirmation' => true]);
        $booking = $this->reserve();
        $this->paymentEvent('PaymentPaid', $this->payment($booking));
        app(BookingService::class)->reject($booking);

        $this->assertSame('rejected', $booking->refresh()->status);
        $this->assertTrue($booking->meta['refund_due'] ?? false);
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->hasTo('maria@example.com')
            && str_contains($mail->render(), 'Du bekommst dein Geld zurück.'));
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->hasTo('host@example.com') && $mail->refundDue);
    }

    public function test_cancelling_a_fully_refunded_booking_does_not_request_another_refund(): void
    {
        $booking = $this->reserve();
        $payment = $this->payment($booking);
        $this->paymentEvent('PaymentPaid', $payment);
        $this->paymentEvent('PaymentRefunded', $payment, true);
        app(BookingService::class)->cancel($booking);

        $this->assertArrayNotHasKey('refund_due', $booking->refresh()->meta);
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->hasTo('host@example.com') && ! $mail->refundDue);
    }

    public function test_paid_rescheduling_without_a_snapshot_keeps_legacy_behavior(): void
    {
        $booking = $this->reserve();
        $booking->update(['type_snapshot' => null]);
        $this->paymentEvent('PaymentPaid', $this->payment($booking));
        $url = $this->checkout->arguments[2];
        $start = '2026-12-08T11:00:00Z';
        $this->postJson($url.'/reschedule', ['start' => $start])->assertUnprocessable();
        $this->assertDatabaseCount(Booking::tableName(), 1);
        $this->expectException(CancelNotAllowedException::class);
        app(BookingService::class)->reschedule($booking, CarbonImmutable::parse($start));
    }

    public function test_duration_checkout_keeps_the_selected_price_and_payment(): void
    {
        $this->type->update(['redirect_url' => 'https://example.test/thanks', 'durations' => [
            ['minutes' => 30, 'price_cents' => 2500, 'label' => null],
            ['minutes' => 60, 'price_cents' => 4500, 'label' => 'Extended'],
        ]]);
        $catalogue = (BookingCatalogue::$all)();
        $this->assertSame(2500, $catalogue['booking.beratung']['amount_cent']);
        $this->assertSame(2500, $catalogue['booking.beratung.30']['amount_cent']);
        $this->assertSame(4500, $catalogue['booking.beratung.60']['amount_cent']);
        $this->assertSame($catalogue['booking.beratung.60'], (BookingCatalogue::$resolve)('booking.beratung.60'));
        $this->assertNull((BookingCatalogue::$resolve)('booking.beratung.90'));

        $this->checkout->beforeResolve = function (): void {
            $durations = $this->type->durations;
            $durations[1]['price_cents'] = 4900;
            $this->type->update(['durations' => $durations]);
        };
        $this->postJson(self::PREFIX.'beratung/book', self::GUEST + [
            'start' => self::START, 'duration' => 60, 'price_cents' => 1,
        ])->assertExactJson(['status' => 'held', 'checkout_url' => 'https://payments.example.com/checkout']);
        $booking = Booking::query()->sole();
        $this->assertSame('booking.beratung.60', $this->checkout->arguments[0]);
        $this->assertSame(4500, $this->checkout->product['amount_cent']);
        $this->assertSame(4900, (BookingCatalogue::$resolve)('booking.beratung.60')['amount_cent']);
        $url = $this->checkout->arguments[2];
        $this->assertSame(4500, $booking->type_snapshot['price_cents']);
        $this->assertSame(60, $booking->duration_minutes);

        $this->type->update(['duration_minutes' => 15, 'price_cents' => 9000, 'durations' => null, 'requires_confirmation' => true]);
        $payment = $this->payment($booking);
        $this->paymentEvent('PaymentPaid', $payment);
        $this->assertSame('booked', $booking->refresh()->status);
        $this->postJson($url.'/reschedule', ['start' => '2026-12-08T11:00:00Z'])->assertUnprocessable();
        $this->assertDatabaseCount(Booking::tableName(), 1);
        $this->assertArrayNotHasKey('moved_to', $booking->refresh()->meta);
        $this->postJson($url.'/cancel')->assertOk();
        $this->assertTrue($booking->refresh()->meta['refund_due']);
        $this->paymentEvent('PaymentRefunded', $payment, true);
        $this->assertTrue($booking->refresh()->meta['refunded']);
        $this->assertArrayNotHasKey('refund_due', $booking->meta);
    }

    /** Decision of 09.12.2026: a guest never moves a paid appointment himself, neither on the manage page nor through the API. */
    public function test_a_guest_cannot_move_a_paid_booking_on_the_manage_page_or_through_the_api(): void
    {
        $booking = $this->reserve();
        $this->paymentEvent('PaymentPaid', $this->payment($booking));
        $url = $this->checkout->arguments[2];
        $this->assertSame('booked', $booking->refresh()->status);

        $page = $this->get($url)->assertOk();
        $page->assertDontSee('reschedule=1', false);
        $this->get($url.'?reschedule=1')->assertOk()->assertDontSee('/reschedule', false);
        $this->postJson($url.'/reschedule', ['start' => '2026-12-08T11:00:00Z'])->assertUnprocessable();
        $this->post($url.'/reschedule', ['start' => '2026-12-08T11:00:00Z'])->assertSessionHasErrors('start');

        $this->assertDatabaseCount(Booking::tableName(), 1);
        $this->assertSame('booked', $booking->refresh()->status);
        $this->assertSame(self::START, $booking->scheduled_at->utc()->toIso8601ZuluString());
    }

    public function test_paid_snapshot_booking_is_not_movable_even_if_the_live_type_became_free(): void
    {
        $booking = $this->reserve();
        $this->paymentEvent('PaymentPaid', $this->payment($booking));
        $this->type->update(['price_cents' => null]);
        $this->expectException(CancelNotAllowedException::class);
        app(BookingService::class)->reschedule($booking->refresh(), CarbonImmutable::parse('2026-12-08T11:00:00Z'));
    }

    public static function busySources(): array
    {
        return ['manual block' => [false], 'calendar feed' => [true]];
    }

    #[DataProvider('busySources')]
    public function test_late_payment_detects_blocks_and_feed_conflicts(bool $feed): void
    {
        $booking = $this->reserve();
        $this->travel(16)->minutes();
        $start = CarbonImmutable::parse(self::START);
        $end = $start->addMinutes(30);
        if ($feed) {
            Feed::create([
                'label' => 'Calendar',
                'url' => 'https://calendar.example.com/feed.ics',
                'busy' => [[$start->toIso8601String(), $end->toIso8601String()]],
            ]);
        } else {
            Block::create(['starts_at' => $start, 'ends_at' => $end]);
        }

        $this->paymentEvent('PaymentPaid', $this->payment($booking));
        $this->assertTrue($booking->refresh()->meta['conflict'] ?? false);
    }

    public function test_releasing_a_hold_removes_the_encrypted_manage_token_only(): void
    {
        $booking = $this->reserve();
        $this->assertArrayHasKey('checkout_manage_token', $booking->meta);
        app(BookingService::class)->releaseHold($booking->external_id, 'checkout_abandoned');
        $this->assertArrayNotHasKey('checkout_manage_token', $booking->refresh()->meta);
        $this->assertFalse(Booking::query()->upcoming()->whereKey($booking->id)->exists());
        $this->get($this->checkout->arguments[2])->assertOk();
    }

    private function reserve(string $start = self::START): Booking
    {
        return app(BookingService::class)->book($this->type, CarbonImmutable::parse($start), self::GUEST)['booking'];
    }

    private function payment(Booking $booking, string $status = 'paid'): BookingPayment
    {
        return BookingPayment::create(['status' => $status, 'meta' => ['booking_external_id' => $booking->external_id]]);
    }

    private function paymentEvent(string $event, BookingPayment $payment, bool $isFull = false): void
    {
        Event::dispatch('Goldnead\\StatamicPayments\\Events\\'.$event, [(object) ['payment' => $payment, 'isFull' => $isFull]]);
    }
}
