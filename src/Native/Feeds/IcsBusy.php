<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Goldnead\StatamicBooking\Models\Host;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property\ICalendar\DateTime;
use Sabre\VObject\Settings;
use Sabre\VObject\TimeZoneUtil;
use Throwable;

/**
 * Macht aus iCalendar-Text (RFC 5545, https://www.rfc-editor.org/rfc/rfc5545) die belegten Zeitspannen:
 * Serien werden ausgeklappt (RRULE, RDATE, EXDATE, Ausnahmen mit RECURRENCE-ID), Zeitzonen und schwebende
 * Zeiten auf die Zeitzone des Gastgeberplans gebracht, `TRANSP:TRANSPARENT` und `STATUS:CANCELLED` zaehlen
 * nicht. Gemeinsam fuer Kalender-Abos ({@see FeedFetcher}) und CalDAV.
 */
class IcsBusy
{
    /**
     * @param  array<string, true>  $skipUids  UIDs, die nicht mitzaehlen (die eigenen Ereignisse des Addons).
     * @return array{list<array{string, string}>, int, int} Zusammengefasste Spannen (UTC, ISO 8601), gelesene und verworfene VEVENTs.
     */
    public function parse(string $body, CarbonImmutable $from, CarbonImmutable $to, array $skipUids = [], ?string $timezone = null): array
    {
        $parser = new CalendarParser;
        $calendar = $parser->parse($body);
        if (! $calendar instanceof VCalendar) {
            throw new RuntimeException;
        }

        // Events without a zone are read in the zone of the host the calendar belongs to.
        $zone = new DateTimeZone($timezone ?? Host::siteTimezone());
        $start = $from->setTimezone($zone);
        $end = $to->setTimezone($zone);

        $groups = [];
        $dropped = 0;
        foreach ($calendar->select('VEVENT') as $event) {
            if (! $event instanceof VEvent) {
                continue;
            }

            try {
                if ($this->prepareEvent($event, $calendar, $zone)) {
                    $uid = (string) $event->__get('UID');
                    if ($uid === '') {
                        throw new RuntimeException;
                    }

                    // Events the addon wrote itself (CalDAV) never close their own slot.
                    if (isset($skipUids[trim($uid)])) {
                        continue;
                    }

                    $groups[$uid][] = $event;
                }
            } catch (Throwable) {
                $dropped++;
                Log::debug('Skipping invalid booking calendar event.');
            }
        }

        // Keep overrides with their series, and isolate expansion errors by UID.
        $calendar->remove('VEVENT');
        $spans = [];
        $limit = Settings::$maxRecurrences;
        Settings::$maxRecurrences = 100000;
        try {
            foreach ($groups as $events) {
                foreach ($events as $event) {
                    $calendar->add($event);
                }

                try {
                    $expanded = $calendar->expand($start->utc()->subDay(), $end->utc()->addDay());
                    $this->collectSpans($expanded, $start, $end, $zone, $spans);
                } catch (Throwable) {
                    $dropped += count($events);
                    Log::debug('Skipping invalid booking calendar event.');
                } finally {
                    $calendar->remove('VEVENT');
                }
            }
        } finally {
            Settings::$maxRecurrences = $limit;
        }

        return [self::merge($spans), $parser->eventsRead, $parser->eventsDropped + $dropped];
    }

    /**
     * @param  list<array{string, string}>  $spans
     * @return list<array{string, string}>
     */
    public static function merge(array $spans): array
    {
        sort($spans);
        $merged = [];
        foreach ($spans as [$from, $to]) {
            $last = array_key_last($merged);
            if ($last !== null && $from <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $to);
            } else {
                $merged[] = [$from, $to];
            }
        }

        return $merged;
    }

    private function prepareEvent(VEvent $event, VCalendar $calendar, DateTimeZone $zone): bool
    {
        // A cancellation can identify the original occurrence without a DTSTART.
        if (! $event->__isset('DTSTART') && strtoupper((string) $event->__get('STATUS')) === 'CANCELLED') {
            $recurrenceId = $event->__get('RECURRENCE-ID');
            if (! $recurrenceId instanceof DateTime) {
                return false;
            }

            $date = clone $recurrenceId;
            $date->name = 'DTSTART';
            $event->add($date);
        }

        // Expand DATE values without DST so multi-day series preserve their length.
        // Attach the schedule zone to floating times before expanding in UTC.
        foreach ($event->children() as $property) {
            if (! $property instanceof DateTime) {
                continue;
            }

            if ($property->hasTime()) {
                $parameter = $property['TZID'];
                $tzid = $parameter instanceof Parameter ? $parameter->getValue() : '';
                if ($property->isFloating() || ($tzid !== '' && ! $this->knowsTimezone($tzid, $calendar))) {
                    $property['TZID'] = $zone->getName();
                }
            }

            $property->getDateTimes($zone);
        }

        $date = $event->__get('DTSTART');
        if (! $date instanceof DateTime) {
            throw new RuntimeException;
        }

        if (! $date->hasTime()) {
            $event->remove('DURATION');
            if (! $event->__isset('DTEND')) {
                $event->add('DTEND', $date->getDateTime()->modify('+1 day')->format('Ymd'), ['VALUE' => 'DATE']);
            }
        } elseif (! $event->__isset('DTEND') && $event->__isset('DURATION')) {
            $finish = $date->getDateTime($zone)->add(DateTimeParser::parseDuration((string) $event->__get('DURATION')));
            $event->add('DTEND', $finish);
            $event->remove('DURATION');
        }

        return true;
    }

    private function knowsTimezone(string $tzid, VCalendar $calendar): bool
    {
        foreach ($calendar->select('VTIMEZONE') as $timezone) {
            if ((string) $timezone->TZID === $tzid) {
                return true;
            }
        }

        try {
            TimeZoneUtil::getTimeZone($tzid, $calendar, true);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** @param list<array{string, string}> $spans */
    private function collectSpans(VCalendar $expanded, CarbonImmutable $start, CarbonImmutable $end, DateTimeZone $zone, array &$spans): void
    {
        foreach ($expanded->select('VEVENT') as $event) {
            if (! $event instanceof VEvent || strtoupper((string) $event->__get('TRANSP')) === 'TRANSPARENT'
                || strtoupper((string) $event->__get('STATUS')) === 'CANCELLED') {
                continue;
            }

            $date = $event->__get('DTSTART');
            $endDate = $event->__get('DTEND');
            if (! $date instanceof DateTime) {
                throw new RuntimeException;
            }

            $from = $date->getDateTime($zone);
            $to = $endDate instanceof DateTime ? $endDate->getDateTime($zone) : $from;

            if ($from < $to && $from < $end && $to > $start) {
                $spans[] = [CarbonImmutable::instance($from)->utc()->toIso8601String(), CarbonImmutable::instance($to)->utc()->toIso8601String()];
            }
        }
    }
}
