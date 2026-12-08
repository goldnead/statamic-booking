<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRequested;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Tests\Fakes\BookingCatalogue;
use Goldnead\StatamicBooking\Tests\Fakes\BookingCheckout;
use Goldnead\StatamicBooking\Tests\Fakes\BookingPayment;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class PaidBookingTest extends TestCase
{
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

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'host@example.com']);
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
        $this->assertSame('cancelled', $booking->status);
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
            $this->assertSame('cancelled', $booking->refresh()->status);
            $this->assertSame($reason, $booking->meta['reason']);
        }

        Mail::assertNothingQueued();
        Event::assertNotDispatched(BookingCancelled::class);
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
        $this->assertSame('cancelled', $expired->refresh()->status);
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
