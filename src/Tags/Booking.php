<?php

namespace Goldnead\StatamicBooking\Tags;

use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Picker;
use Goldnead\StatamicBooking\Support\Language;
use Illuminate\Support\Facades\Log;
use Statamic\Facades\Site;
use Statamic\Tags\Tags;

class Booking extends Tags
{
    protected static $handle = 'booking';

    public function calendar(): string
    {
        $handle = (string) $this->params->get('type', '');
        $event = $handle ? EventType::query()->where('handle', $handle)->where('active', true)->first() : null;

        if ($event === null) {
            $key = 'statamic-booking.invalid-calendar-type.'.$handle;
            $attributes = request()->attributes;
            if (! $attributes->has($key)) {
                $attributes->set($key, true);
                Log::warning('statamic-booking: missing, unknown or inactive calendar event type.', ['type' => $handle]);
            }

            return '';
        }

        return view('statamic-booking::calendar', app(Picker::class)->calendar(
            $event,
            $this->locale($event),
            [request()->query('booking_month'), $this->params->get('month')],
            in_array($this->params->get('first_weekday'), [7, '7'], true),
            $this->requestedDuration($event),
            request()->query('booking_day'),
        ) + [
            'class' => (string) $this->params->get('class', ''),
            'steps' => $this->params->bool('steps', false),
            'counts' => $this->params->bool('counts', true),
            'intro' => (string) $this->params->get('intro', ''),
        ])->render();
    }

    public function picker(): string
    {
        $handle = (string) $this->params->get('type', '');
        $event = $handle ? EventType::query()->where('handle', $handle)->where('active', true)->first() : null;

        if ($event === null) {
            $key = 'statamic-booking.invalid-picker-type.'.$handle;
            $attributes = request()->attributes;
            if (! $attributes->has($key)) {
                $attributes->set($key, true);
                Log::warning('statamic-booking: missing, unknown or inactive picker event type.', ['type' => $handle]);
            }

            return '';
        }

        return view('statamic-booking::picker', app(Picker::class)->data(
            $event,
            $this->locale($event),
            (int) $this->params->get('days', 14),
            duration: $this->requestedDuration($event),
        ) + ['class' => (string) $this->params->get('class', '')])->render();
    }

    /**
     * The language of the form: the `locale` parameter of the tag wins, then the language of the event type,
     * then the locale of the current site. The form posts it back, so the booking keeps it.
     */
    private function locale(EventType $event): string
    {
        $locale = $this->params->get('locale') ?? Language::normalize($event->language) ?? Site::current()->locale();

        return str_replace('_', '-', (string) $locale);
    }

    private function requestedDuration(EventType $event): mixed
    {
        $type = request()->query('booking_type');
        $previousType = old('_booking_type');
        $duration = $previousType === $event->handle ? old('duration') : null;

        return $duration ?? ($type === $event->handle ? request()->query('booking_duration') : null);
    }
}
