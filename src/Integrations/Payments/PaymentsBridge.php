<?php

namespace Goldnead\StatamicBooking\Integrations\Payments;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\CheckoutFailedException;
use Goldnead\StatamicBooking\Native\CheckoutRefusedException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Throwable;

class PaymentsBridge
{
    private const CHECKOUT = 'Goldnead\StatamicPayments\Support\Checkout';

    private const CATALOGUE = 'Goldnead\StatamicPayments\Support\Catalogue';

    private const PAYMENT = 'Goldnead\StatamicPayments\Models\Payment';

    private const EVENTS = 'Goldnead\StatamicPayments\Events\\';

    private const CHECKOUT_PRODUCT = 'statamic-booking.checkout-product';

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
            $reserved = Context::getHidden(self::CHECKOUT_PRODUCT);
            if (is_array($reserved) && ($reserved['handle'] ?? null) === $handle) {
                return $reserved;
            }

            if (preg_match('/^booking\.([a-z0-9_-]+)(?:\.\d+)?$/D', $handle, $parts) !== 1) {
                return null;
            }

            $type = EventType::query()->where('active', true)->whereNotNull('price_cents')
                ->where('handle', $parts[1])->first();

            return $type === null ? null : (self::products($type)[$handle] ?? null);
        });
        $catalogue::contribute(fn () => EventType::query()->where('active', true)->whereNotNull('price_cents')
            ->get()->flatMap(self::products(...))->all());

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

    /** @return array<string, array{handle: string, name: string, amount_cent: int|null, currency: string}> */
    private static function products(EventType $type): array
    {
        $handle = 'booking.'.$type->handle;
        $products = [$handle => [
            'handle' => $handle,
            'name' => $type->title,
            'amount_cent' => $type->price_cents,
            'currency' => $type->currency,
        ]];
        foreach ($type->durations ?? [] as $duration) {
            if ($duration['price_cents'] !== null) {
                $variant = $handle.'.'.$duration['minutes'];
                $products[$variant] = [
                    'handle' => $variant,
                    'name' => $type->title.' ('.($duration['label'] ?: $duration['minutes'].' min').')',
                    'amount_cent' => $duration['price_cents'],
                    'currency' => $type->currency,
                ];
            }
        }

        return $products;
    }

    public static function start(EventType $type, Booking $booking, string $manageUrl): string
    {
        try {
            $checkout = app(self::CHECKOUT);
            $handle = 'booking.'.$type->handle;
            if ($type->durations && $booking->duration_minutes !== $type->durations[0]['minutes']) {
                $handle .= '.'.$booking->duration_minutes;
            }
            // Checkout::lines() verwendet Catalogue::find(), das Konfiguration vor Resolvern
            // liest. Ein dort doppelt vergebener Handle darf keinen anderen Preis durchsetzen.
            // https://github.com/goldnead/statamic-payments/blob/main/src/Support/Catalogue.php
            if (isset(((array) config('statamic-payments.products'))[$handle])) {
                throw new CheckoutRefusedException(__('statamic-booking::native.checkout_refused'));
            }

            $product = self::products($type)[$handle];
            // Ein CP-Speichervorgang nach der Reservierung darf den Preis dieses Checkouts nicht ändern.
            // https://laravel.com/docs/12.x/context#scoped-context
            $result = Context::scope(fn () => $checkout->start($handle, [
                'email' => $booking->email,
                'name' => $booking->name,
            ], $manageUrl, null, ['meta' => ['booking_external_id' => $booking->external_id]]), hidden: [
                self::CHECKOUT_PRODUCT => $product,
            ]);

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
