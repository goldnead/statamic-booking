<?php

namespace Goldnead\StatamicBooking\Integrations\WebhookManager;

use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRequested;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Models\Booking;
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
                    'payload' => fn ($event) => self::payload($event->booking),
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not register webhook triggers.', ['exception' => $e->getMessage()]);
        }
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
