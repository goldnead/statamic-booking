<?php

namespace Goldnead\StatamicBooking\Http\Resources\Cp;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\TypeSnapshot;
use Illuminate\Http\Resources\Json\JsonResource;
use Statamic\Facades\Action;

/**
 * One row.
 *
 * @mixin Booking
 *
 * Names and addresses appear here and nowhere else in this package. The Antlers
 * tags, which anyone can drop into a public template, carry none of it.
 */
class ListedBooking extends JsonResource
{
    public function toArray($request)
    {
        /** @var Booking $booking */
        $booking = $this->resource;

        return [
            'id' => $this->id,
            'actions' => $this->resource->isNative() ? Action::for($this->resource) : [],
            'endpoint' => $this->endpoint,
            'event_type' => $booking->snapshot()?->title,
            'answers' => TypeSnapshot::answers($booking),
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'duration_minutes' => $this->duration_minutes,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'conflict_label' => $this->conflictLabel(),
            'name' => $this->name,
            'email' => $this->email,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * A late payment that landed on a slot somebody else took (`true`) or on an
     * appointment already in the past (`'past'`). The host has to act on either,
     * so the row says so instead of looking like any other booking.
     */
    protected function conflictLabel(): ?string
    {
        return match ($this->meta['conflict'] ?? null) {
            null, false => null,
            'past' => __('statamic-booking::messages.conflict_past'),
            default => __('statamic-booking::messages.conflict_double'),
        };
    }

    /**
     * A status the package does not know shows its raw value rather than a
     * missing translation key. `statamic-booking::messages.status_xyz` in the
     * interface tells the reader nothing and looks like a broken install.
     */
    protected function statusLabel(): string
    {
        $key = 'statamic-booking::messages.status_'.$this->status;
        $label = __($key);

        return $label === $key ? (string) $this->status : $label;
    }
}
