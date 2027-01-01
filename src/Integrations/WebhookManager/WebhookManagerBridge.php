<?php

namespace Goldnead\StatamicBooking\Integrations\WebhookManager;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRequested;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Goldnead\StatamicBooking\Native\TypeSnapshot;
use Illuminate\Support\Facades\Log;
use Throwable;

class WebhookManagerBridge
{
    private const FACADE = '\Goldnead\WebhookManager\Facades\WebhookManager';

    public static function register(): void
    {
        $facade = self::FACADE;
        if (! class_exists($facade) || ! app()->bound('webhook-manager')) {
            return;
        }

        try {
            $manager = $facade::getFacadeRoot();
            if (! is_object($manager) || ! method_exists($manager, 'registerEventTrigger')) {
                return;
            }

            foreach ([
                'made' => BookingMade::class,
                'requested' => BookingRequested::class,
                'rescheduled' => BookingRescheduled::class,
                'cancelled' => BookingCancelled::class,
            ] as $status => $event) {
                $manager->registerEventTrigger($event, [
                    'handle' => 'booking.'.$status,
                    'label' => 'Booking — '.$status,
                    'source_type' => 'booking',
                    'payload' => fn ($event) => self::payload($event->booking) + self::eventFields($event),
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not register webhook triggers.', ['exception' => $e->getMessage()]);
        }
    }

    /**
     * What the event knows beyond the row. Every key is always there, null where it does not apply.
     * `cancelled_by` only for native bookings: a provider's webhook does not say who cancelled.
     *
     * @return array<string, string|null>
     */
    private static function eventFields(BookingMade|BookingRequested|BookingRescheduled|BookingCancelled $event): array
    {
        $booking = $event->booking;
        $cancelled = $event instanceof BookingCancelled;
        $previous = $event instanceof BookingRescheduled ? $event->previousExternalId : null;
        $previousStart = $event instanceof BookingRescheduled ? $event->previousScheduledAt : null;
        // Native bookings keep the reason on the row, a provider sends it with its payload.
        $reason = $cancelled
            ? mb_substr(trim((string) ($booking->meta['cancel_reason'] ?? $event->payload['cancellationReason'] ?? '')), 0, 500)
            : '';
        $zoom = Conference::provider($booking) === Conference::ZOOM ? (Conference::state($booking)['id'] ?? null) : null;

        return [
            'cancellation_reason' => $reason === '' ? null : $reason,
            'cancelled_by' => $cancelled && ! $event->expired && $booking->isNative() ? ($event->byGuest ? 'guest' : 'host') : null,
            'previous_external_id' => $previous,
            'previous_scheduled_at' => $previousStart === null ? null
                : CarbonImmutable::instance($previousStart)->utc()->toIso8601String(),
            'conference_id' => $zoom === null ? null : (string) $zoom,
        ];
    }

    /** @return array<string, mixed> */
    private static function payload(Booking $booking): array
    {
        return [
            'reference' => $booking->external_id,
            'external_id' => $booking->external_id,
            'status' => $booking->status,
            'event_type' => $booking->snapshot()?->handle,
            'scheduled_at' => $booking->scheduled_at?->utc()->toIso8601String(),
            'duration' => $booking->duration_minutes,
            'timezone' => $booking->timezone,
            'name' => $booking->name,
            'email' => $booking->email,
            'meeting_url' => $booking->meeting_url,
            'endpoint' => $booking->endpoint,
        ] + ($booking->isNative() ? TypeSnapshot::publicPayload($booking) : []);
    }
}
