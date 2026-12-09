<?php

namespace Goldnead\StatamicBooking\Native;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use LogicException;

class Ics
{
    public static function render(Booking $booking, EventType $type, ?string $host, bool $cancelled = false, ?CarbonImmutable $now = null, int $sequence = 0): string
    {
        $start = $booking->scheduled_at?->toImmutable()->utc()
            ?? throw new LogicException('A calendar attachment needs a start date.');
        $type = $booking->snapshot($type) ?? $type;
        $end = $start->addMinutes($booking->duration_minutes ?? 0);
        $format = 'Ymd\THis\Z';
        [$zoneLines, $dateLines] = self::dates($start, $end, $booking->timezone, $booking->type_snapshot !== null);
        $description = $type->description ?? '';
        if ($booking->timezone !== null) {
            $local = $start->setTimezone($booking->timezone)->format('Y-m-d H:i').' – '.$end->setTimezone($booking->timezone)->format('Y-m-d H:i');
            $description = trim($description."\n\n".$local.' ('.$booking->timezone.')');
        }

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Goldnead//Statamic Booking//EN',
            'METHOD:'.($cancelled ? 'CANCEL' : 'REQUEST'),
            ...$zoneLines,
            'BEGIN:VEVENT',
            'UID:'.self::uid($booking),
            // RFC 5546: a changed event (here: the meeting link arrived later) has the same UID and a higher SEQUENCE.
            'SEQUENCE:'.($cancelled ? max(1, $sequence) : $sequence),
            'DTSTAMP:'.($now ?? CarbonImmutable::now())->utc()->format($format),
            ...$dateLines,
            'SUMMARY:'.self::escape($type->title),
            'DESCRIPTION:'.self::escape($description),
            'LOCATION:'.self::escape(Conference::location($booking, $type) ?? ''),
        ];

        if (preg_match('#^https?://#i', (string) $booking->meeting_url) === 1) {
            // RFC 5545 3.8.4.6: the web page of the meeting, so calendars show a join button.
            // A URI value is not TEXT: commas and semicolons stay as they are, whitespace and control characters go.
            $lines[] = 'URL:'.preg_replace('/[\x00-\x20\x7F]/', '', (string) $booking->meeting_url);
        }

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

    /** @return array{list<string>, list<string>} */
    private static function dates(CarbonImmutable $start, CarbonImmutable $end, ?string $timezone, bool $hasSnapshot): array
    {
        $utc = [[], ['DTSTART:'.$start->format('Ymd\THis\Z'), 'DTEND:'.$end->format('Ymd\THis\Z')]];
        if (! $hasSnapshot || $timezone === null || $timezone === 'UTC') {
            return $utc;
        }

        // RFC 5545 §3.3.5 und §3.6.5: TZID braucht VTIMEZONE. Bei doppelt
        // vorkommenden Uhrzeiten bleibt die absolute UTC-Zeit eindeutig.
        // https://www.rfc-editor.org/rfc/rfc5545
        $zone = new DateTimeZone($timezone);
        $transitions = $zone->getTransitions($start->subDays(2)->timestamp, $end->addDays(2)->timestamp);
        if (! $transitions) {
            return $utc;
        }

        $lines = ['BEGIN:VTIMEZONE', 'TZID:'.self::escape($timezone)];
        $previousOffset = $transitions[0]['offset'];
        foreach ($transitions as $transition) {
            $offset = $transition['offset'];
            $timestamp = $transition['ts'];
            if ($offset < $previousOffset) {
                $overlap = $previousOffset - $offset;
                foreach ([$start->timestamp, $end->timestamp] as $instant) {
                    if ($instant >= $timestamp - $overlap && $instant < $timestamp + $overlap) {
                        return $utc;
                    }
                }
            }

            $kind = $transition['isdst'] ? 'DAYLIGHT' : 'STANDARD';
            array_push($lines, 'BEGIN:'.$kind, 'DTSTART:'.gmdate('Ymd\THis', $timestamp + $previousOffset),
                'TZOFFSETFROM:'.self::offset($previousOffset), 'TZOFFSETTO:'.self::offset($offset), 'END:'.$kind);
            $previousOffset = $offset;
        }
        $lines[] = 'END:VTIMEZONE';

        return [$lines, [
            'DTSTART;TZID='.$timezone.':'.$start->setTimezone($zone)->format('Ymd\THis'),
            'DTEND;TZID='.$timezone.':'.$end->setTimezone($zone)->format('Ymd\THis'),
        ]];
    }

    private static function offset(int $seconds): string
    {
        $absolute = abs($seconds);

        return sprintf('%s%02d%02d', $seconds < 0 ? '-' : '+', intdiv($absolute, 3600), intdiv($absolute % 3600, 60))
            .($absolute % 60 === 0 ? '' : sprintf('%02d', $absolute % 60));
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
