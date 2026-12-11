<?php

namespace Goldnead\StatamicBooking\Native;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;

final class TypeSnapshot
{
    private const FIELDS = [
        'handle', 'title', 'description', 'duration_minutes', 'price_cents', 'currency',
        'location_type', 'location_value', 'buffer_before_minutes', 'buffer_after_minutes',
        'cancel_cutoff_hours', 'requires_confirmation', 'reminder_minutes_before', 'questions', 'redirect_url',
        'conference_provider', 'mail_group',
    ];

    /** @return array<string, mixed> */
    public static function capture(EventType $type, string $language): array
    {
        return array_replace(array_fill_keys(self::FIELDS, null), $type->only(self::FIELDS), ['language' => $language]);
    }

    public static function type(Booking $booking, ?EventType $type = null): ?EventType
    {
        $type ??= $booking->eventType;
        if ($booking->type_snapshot === null) {
            return $type;
        }

        $settings = $type === null ? new EventType : clone $type;
        $settings->slot_interval_minutes ??= $type->duration_minutes ?? $booking->duration_minutes;

        return $settings->forceFill(array_intersect_key($booking->type_snapshot, array_flip(self::FIELDS)));
    }

    /** @return list<array{handle: string, label: string, value: string|int|float|bool}> */
    public static function answers(Booking $booking): array
    {
        $questions = array_column($booking->snapshot()->questions ?? [], null, 'handle');
        $answers = $booking->meta['answers'] ?? [];
        $result = [];

        foreach (is_array($answers) ? $answers : [] as $handle => $value) {
            if (is_scalar($value)) {
                $result[] = [
                    'handle' => (string) $handle,
                    'label' => $questions[$handle]['label'] ?? (string) $handle,
                    'value' => ($questions[$handle]['type'] ?? null) === 'checkbox'
                        ? in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true)
                        : $value,
                ];
            }
        }

        return $result;
    }

    public static function answerText(string|int|float|bool $value, ?string $language = null): string
    {
        return is_bool($value) ? __('statamic-booking::native.answer_'.($value ? 'yes' : 'no'), [], $language) : (string) $value;
    }

    /**
     * The payload for webhooks that leave the house: the same keys as `payload()`, but the snapshot
     * carries only what the guest sees anyway. The question list, the redirect address and the
     * internal settings (cancellation deadline, reminders, provider) stay inside.
     *
     * @return array<string, mixed>
     */
    public static function publicPayload(Booking $booking): array
    {
        $payload = self::payload($booking);
        $snapshot = $payload['type_snapshot'];
        $payload['type_snapshot'] = is_array($snapshot) ? array_intersect_key(
            $snapshot,
            array_flip(['title', 'duration_minutes', 'price_cents', 'currency', 'location_type', 'location_value', 'language']),
        ) : null;

        return $payload;
    }

    /**
     * The native part of a booking's event payload.
     *
     * `kind`, `session_id`, `seats_left`, `capacity` and `hosts` are appended
     * after the original keys, which keep their order. `seats_left` and
     * `capacity` are only set for a guest of a group session (null otherwise),
     * and `seats_left` is taken at the moment the payload is built. `hosts` is
     * everybody in a collective booking, otherwise the single `host_id`, otherwise
     * an empty list. A booking without a type kind is a single appointment.
     *
     * @return array<string, mixed>
     */
    public static function payload(Booking $booking): array
    {
        $kind = $booking->eventType->kind ?? EventType::KIND_SINGLE;
        $session = $booking->session;

        if ($kind === EventType::KIND_COLLECTIVE) {
            $hosts = $booking->hosts->sortBy('id')->values();
        } else {
            $hosts = $booking->host === null ? collect() : collect([$booking->host]);
        }

        return [
            'type_snapshot' => $booking->type_snapshot,
            'answers' => self::answers($booking),
            'kind' => $kind,
            'session_id' => $booking->session_id,
            'seats_left' => $session === null ? null : $session->capacity - $session->seatsTaken(),
            'capacity' => $session?->capacity,
            'hosts' => $hosts->map(fn ($host) => ['id' => $host->id, 'name' => $host->name])->all(),
        ];
    }
}
