<?php

namespace Goldnead\StatamicBooking\Integrations\Payments;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\CheckoutFailedException;
use Goldnead\StatamicBooking\Native\CheckoutRefusedException;
use Illuminate\Support\Facades\Event;
use Throwable;

class PaymentsBridge
{
    private const CHECKOUT = 'Goldnead\StatamicPayments\Support\Checkout';

    private const CATALOGUE = 'Goldnead\StatamicPayments\Support\Catalogue';

    private const PAYMENT = 'Goldnead\StatamicPayments\Models\Payment';

    private const EVENTS = 'Goldnead\StatamicPayments\Events\\';

    public static function available(): bool
    {
        return class_exists(self::CHECKOUT);
    }

    public static function register(): void
    {
        if (! self::available()) {
            return;
        }

        $catalogue = self::CATALOGUE;
        $catalogue::extend(function (string $handle): ?array {
            if (! str_starts_with($handle, 'booking.')) {
                return null;
            }

            $type = EventType::query()->where('active', true)->whereNotNull('price_cents')
                ->where('handle', substr($handle, strlen('booking.')))->first();

            return $type === null ? null : self::product($type);
        });
        $catalogue::contribute(fn () => EventType::query()->where('active', true)->whereNotNull('price_cents')
            ->get()->keyBy(fn (EventType $type) => 'booking.'.$type->handle)->map(self::product(...))->all());

        Event::listen(self::EVENTS.'PaymentPaid', function ($event): void {
            if ($id = self::bookingId($event->payment)) {
                app(BookingService::class)->paymentPaid($id, $event->payment->getKey());
            }
        });

        foreach (['PaymentFailed' => 'payment_failed', 'CheckoutAbandoned' => 'checkout_abandoned'] as $event => $reason) {
            Event::listen(self::EVENTS.$event, function ($event) use ($reason): void {
                if ($id = self::bookingId($event->payment)) {
                    app(BookingService::class)->releaseHold($id, $reason);
                }
            });
        }

        Event::listen(self::EVENTS.'PaymentRefunded', function ($event): void {
            if ($event->isFull && ($id = self::bookingId($event->payment))) {
                app(BookingService::class)->paymentRefunded($id, $event->payment->getKey());
            }
        });
    }

    /** @return array{handle: string, name: string, amount_cent: int|null, currency: string} */
    private static function product(EventType $type): array
    {
        return [
            'handle' => 'booking.'.$type->handle,
            'name' => $type->title,
            'amount_cent' => $type->price_cents,
            'currency' => $type->currency,
        ];
    }

    public static function start(EventType $type, Booking $booking, string $manageUrl): string
    {
        try {
            $checkout = app(self::CHECKOUT);
            $result = $checkout->start('booking.'.$type->handle, [
                'email' => $booking->email,
                'name' => $booking->name,
            ], $manageUrl, null, ['meta' => ['booking_external_id' => $booking->external_id]]);

            if ($result === null) {
                throw new CheckoutRefusedException($checkout->refusal() ?? __('statamic-booking::native.checkout_refused'));
            }

            return $result->checkoutUrl;
        } catch (CheckoutRefusedException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new CheckoutFailedException('Could not start the booking checkout.', previous: $e);
        }
    }

    public static function hasPaid(string $externalId): bool
    {
        $payment = self::PAYMENT;

        return class_exists($payment) && $payment::query()
            ->where('meta->booking_external_id', $externalId)
            ->where(fn ($query) => $query->where('status', $payment::STATUS_PAID)->orWhereNotNull('paid_at'))
            ->exists();
    }

    private static function bookingId(object $payment): ?string
    {
        $id = $payment->meta['booking_external_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }
}
