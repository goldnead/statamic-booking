<?php

namespace Goldnead\StatamicBooking\Native;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\Conference\Conference;

final class IcsFeed
{
    /** @param  Host|null  $host  Whose appointments to list; all of them when null. */
    public function render(?Host $host = null): string
    {
        $header = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Goldnead//Statamic Booking//EN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.Ics::escape(__('statamic-booking::native.subscription_name')),
            'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
            'X-PUBLISHED-TTL:PT1H',
        ];
        $body = implode("\r\n", array_map(Ics::fold(...), $header))."\r\n";

        Booking::query()
            ->select(['id', 'endpoint', 'external_id', 'event_type_id', 'status', 'scheduled_at', 'duration_minutes', 'name', 'meeting_url', 'created_at', 'updated_at', 'type_snapshot'])
            ->with('eventType:id,title,location_value')
            ->when($host !== null, fn ($query) => $query->forHost($host))
            ->whereNull('cancelled_at')
            ->whereNotIn('status', [Booking::STATUS_CANCELLED, Booking::STATUS_REJECTED, Booking::STATUS_EXPIRED])
            // A lapsed hold is bookable again (as in SlotFinder), so it does not belong in the feed.
            ->where(fn ($query) => $query->where('status', '!=', Booking::STATUS_HELD)
                ->orWhere('hold_expires_at', '>', UtcDateTime::format(CarbonImmutable::now('UTC'))))
            ->where('scheduled_at', '>=', UtcDateTime::format(CarbonImmutable::today('UTC')->subDays(30)))
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->limit(2000)
            ->chunk(200, function ($bookings) use (&$body): void {
                foreach ($bookings as $booking) {
                    $body .= implode("\r\n", array_map(Ics::fold(...), $this->event($booking)))."\r\n";
                }
            });

        return $body."END:VCALENDAR\r\n";
    }

    /** @return list<string> */
    private function event(Booking $booking): array
    {
        $start = $booking->scheduled_at;
        $stamp = $booking->updated_at ?? $booking->created_at ?? $start;
        $format = 'Ymd\THis\Z';
        $type = $booking->snapshot();
        $endpointLabel = config('statamic-booking.endpoints.'.$booking->endpoint.'.label');
        $title = $type->title ?? ($endpointLabel ?: __('statamic-booking::native.subscription_appointment'));
        $name = preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]/u', '', $booking->name ?? '') ?? '';
        $summary = $name === '' ? $title : __('statamic-booking::native.subscription_summary', ['title' => $title, 'guest' => $name]);
        $suffix = match ($booking->status) {
            Booking::STATUS_REQUESTED => __('statamic-booking::native.subscription_requested'),
            Booking::STATUS_HELD => __('statamic-booking::native.subscription_held'),
            default => '',
        };

        $url = preg_match('#^https?://#i', (string) $booking->meeting_url) === 1
            ? ['URL:'.preg_replace('/[\x00-\x20\x7F]/', '', (string) $booking->meeting_url)]
            : [];

        return [
            'BEGIN:VEVENT',
            'UID:'.Ics::uid($booking),
            'SEQUENCE:0',
            'DTSTAMP:'.$stamp->toImmutable()->utc()->format($format),
            'DTSTART:'.$start->format($format),
            ...($booking->duration_minutes > 0 ? ['DTEND:'.$start->addMinutes($booking->duration_minutes)->format($format)] : []),
            'STATUS:'.($suffix === '' ? 'CONFIRMED' : 'TENTATIVE'),
            'SUMMARY:'.Ics::escape($summary.$suffix),
            'DESCRIPTION:',
            'LOCATION:'.Ics::escape(Conference::location($booking, $type) ?? ''),
            ...$url,
            'END:VEVENT',
        ];
    }
}
