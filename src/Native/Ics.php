<?php

namespace Goldnead\StatamicBooking\Native;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use LogicException;

class Ics
{
    public static function render(Booking $booking, EventType $type, ?string $host, bool $cancelled = false, ?CarbonImmutable $now = null): string
    {
        $start = $booking->scheduled_at?->toImmutable()->utc()
            ?? throw new LogicException('A calendar attachment needs a start date.');
        $format = 'Ymd\THis\Z';

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Goldnead//Statamic Booking//EN',
            'METHOD:'.($cancelled ? 'CANCEL' : 'REQUEST'),
            'BEGIN:VEVENT',
            'UID:'.self::uid($booking),
            'SEQUENCE:'.($cancelled ? '1' : '0'),
            'DTSTAMP:'.($now ?? CarbonImmutable::now())->utc()->format($format),
            'DTSTART:'.$start->format($format),
            'DTEND:'.$start->addMinutes($booking->duration_minutes ?? 0)->format($format),
            'SUMMARY:'.self::escape($type->title),
            'DESCRIPTION:'.self::escape($type->description ?? ''),
            'LOCATION:'.self::escape($booking->meeting_url ?? ($type->location_type === 'link' ? '' : ($type->location_value ?? ''))),
        ];

        if ($cancelled) {
            $lines[] = 'STATUS:CANCELLED';
        }

        if ($host !== null) {
            $lines[] = 'ORGANIZER:mailto:'.self::calendarAddress($host);
        }

        if ($booking->email !== null) {
            $lines[] = 'ATTENDEE:mailto:'.self::calendarAddress($booking->email);
        }

        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    public static function uid(Booking $booking): string
    {
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';

        return self::escape($booking->external_id.'@'.$appHost);
    }

    public static function escape(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $value) ?? $value;

        return strtr($value, ['\\' => '\\\\', ';' => '\\;', ',' => '\\,', "\n" => '\\n']);
    }

    private static function calendarAddress(string $email): string
    {
        return str_replace('%40', '@', rawurlencode($email));
    }

    public static function fold(string $line): string
    {
        $folded = '';
        while (strlen($line) > 75) {
            $segment = mb_strcut($line, 0, 75, 'UTF-8');
            $folded .= $segment."\r\n";
            $line = ' '.substr($line, strlen($segment));
        }

        return $folded.$line;
    }
}
