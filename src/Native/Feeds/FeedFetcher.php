<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Schedule;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LengthException;
use RuntimeException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property\ICalendar\DateTime;
use Sabre\VObject\Settings;
use Sabre\VObject\TimeZoneUtil;
use Throwable;

class FeedFetcher
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    /** Set when the time budget cut a refresh short. */
    private bool $deadlineExceeded = false;

    public function __construct(private readonly HostResolver $hosts) {}

    /** Whether the calendar was fetched and understood. */
    public function refresh(Feed $feed): bool
    {
        $feed->update(['attempted_at' => CarbonImmutable::now()]);

        return $this->refreshFeed($feed);
    }

    public function refreshStale(int $maxAgeSeconds = 60, float $budgetSeconds = 10.0): void
    {
        $deadline = hrtime(true) + (int) ($budgetSeconds * 1_000_000_000);
        $now = CarbonImmutable::now();
        $cutoff = $now->subSeconds($maxAgeSeconds);
        $retryCutoff = UtcDateTime::format($now->subSeconds(120));

        $stale = Feed::query()->where('active', true)
            ->where(fn ($query) => $query->whereNull('fetched_at')->orWhere('fetched_at', '<', $cutoff))
            ->where(fn ($query) => $query->whereNull('attempted_at')->orWhere('attempted_at', '<=', $retryCutoff));

        $total = (clone $stale)->count();
        $done = 0;
        $this->deadlineExceeded = false;

        foreach ((clone $stale)->lazyById() as $feed) {
            if (hrtime(true) >= $deadline) {
                break;
            }

            $claimed = (clone $stale)->whereKey($feed->id)->toBase()
                ->update(['attempted_at' => UtcDateTime::format(CarbonImmutable::now())]);

            if ($claimed === 1) {
                $this->refreshFeed($feed, $deadline);
            }

            if ($this->deadlineExceeded) {
                break;
            }

            $done++;
        }

        if ($done < $total) {
            Log::warning('Booking calendar refresh deadline exceeded.', [
                'feeds_skipped' => $total - $done,
                'feeds_total' => $total,
            ]);
        }
    }

    private function refreshFeed(Feed $feed, ?int $deadline = null): bool
    {
        $url = null;
        $address = null;
        $error = 'Calendar request failed.';

        try {
            $address = $feed->url;
            $url = preg_replace('~^(?:webcal|http)://~i', 'https://', $address);
            $response = $this->download($url, $feed, $deadline, $error);
            if ($response === null) {
                return $this->abortedByDeadline($feed);
            }

            if ($response->status() === 304) {
                $this->saveResult($feed, ['fetched_at' => CarbonImmutable::now(), 'last_error' => null]);

                return true;
            }

            if (! $response->successful()) {
                $error = 'Calendar request returned HTTP '.$response->status().'.';
                throw new RuntimeException;
            }

            $body = $response->body();
            if (strlen($body) > self::MAX_BYTES) {
                throw new LengthException;
            }

            if ($deadline !== null && hrtime(true) >= $deadline) {
                return $this->abortedByDeadline($feed);
            }

            $error = 'Invalid or unsupported iCalendar data.';
            [$busy, $read, $dropped] = $this->parseBusy($body, CarbonImmutable::now());

            if ($dropped > 0) {
                // Counts only: the events themselves are private.
                Log::warning('Booking calendar events were dropped.', [
                    'feed_id' => $feed->id,
                    'events_read' => $read,
                    'events_dropped' => $dropped,
                ]);
            }

            if ($read > 0 && $dropped >= $read) {
                // Nothing usable is left, so the old data must not pass for a fresh, empty calendar.
                $error = 'All calendar events were invalid.';
                throw new RuntimeException;
            }

            if ($deadline !== null && hrtime(true) >= $deadline) {
                return $this->abortedByDeadline($feed);
            }
        } catch (Throwable $exception) {
            if ($exception instanceof LengthException) {
                $error = 'Calendar response exceeds 5 MB.';
            }

            $this->saveResult($feed, ['last_error' => $error]);
            $addresses = array_filter([$address, $url]);
            Log::warning('Booking calendar refresh failed.', [
                'feed_id' => $feed->id,
                'label' => str_replace($addresses, '[redacted]', $feed->label),
                // $error is the fixed text stored on the feed, so it never carries the address.
                'error' => $error,
                'exception' => $exception::class,
            ]);

            return false;
        }

        $this->saveResult($feed, [
            'busy' => $busy,
            'fetched_at' => CarbonImmutable::now(),
            'last_error' => null,
            'etag' => $this->validator($response, 'ETag'),
            'last_modified' => $this->validator($response, 'Last-Modified'),
        ]);

        return true;
    }

    private function abortedByDeadline(Feed $feed): bool
    {
        $this->deadlineExceeded = true;
        $this->saveResult($feed, ['last_error' => 'Refresh deadline exceeded.']);

        return false;
    }

    /** @param array<string, mixed> $values */
    private function saveResult(Feed $feed, array $values): void
    {
        $updated = (clone $feed)->fill($values);

        // A feed edited while this fetch was in flight must keep the new URL's state.
        $query = Feed::query()->whereKey($feed->id)->where('url', $feed->getRawOriginal('url'));
        if ((clone $query)->update($updated->getDirty())) {
            $feed->refresh();
        } elseif (! $query->exists()) {
            Log::info('Booking calendar feed changed during refresh.', ['feed_id' => $feed->id]);
        }
    }

    private function download(string $url, Feed $feed, ?int $deadline, string &$error): ?Response
    {
        $headers = array_filter([
            'If-None-Match' => $feed->etag,
            'If-Modified-Since' => $feed->last_modified,
        ], fn (?string $value) => $value !== null && $value !== '');

        $redirects = 0;
        $retry = true;
        $pin = $this->pinAddress($url, $error);
        $handler = new CurlHandler;
        while (true) {
            $timeout = $deadline === null ? 8.0 : min(8.0, ($deadline - hrtime(true)) / 1e9);
            if ($timeout < 0.001) {
                return null;
            }

            try {
                $response = Http::withHeaders($headers)->timeout($timeout)->withoutRedirecting()
                    ->setHandler($handler)->withOptions([
                        'decode_content' => false,
                        'proxy' => '',
                        'curl' => [CURLOPT_RESOLVE => $pin],
                        'progress' => static function (float $size, float $received): void {
                            if (max($size, $received) > self::MAX_BYTES) {
                                throw new LengthException;
                            }
                        },
                    ])->get($url);
            } catch (ConnectionException $exception) {
                if (! $retry) {
                    throw $exception;
                }

                $retry = false;

                continue;
            }

            if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                $error = 'Invalid calendar redirect.';
                $location = $response->header('Location');
                if ($redirects === 3 || $location === '') {
                    throw new RuntimeException;
                }

                $target = (string) UriResolver::resolve(new Uri($url), new Uri($location));
                if (strcasecmp((string) parse_url($url, PHP_URL_HOST), (string) parse_url($target, PHP_URL_HOST)) !== 0
                    || parse_url($url, PHP_URL_PORT) !== parse_url($target, PHP_URL_PORT)) {
                    $headers = [];
                }
                $url = $target;
                $pin = $this->pinAddress($url, $error);
                $redirects++;

                continue;
            }

            if ($response->successful() || $response->status() === 304 || ! $retry) {
                return $response;
            }

            $retry = false;
        }
    }

    /** @return list<string> */
    private function pinAddress(string $url, string &$error): array
    {
        $error = 'Invalid HTTP(S) calendar address.';
        if (! preg_match('~^https://~i', $url) || ! filter_var($url, FILTER_VALIDATE_URL)
            || parse_url($url, PHP_URL_USER) !== null || str_contains($url, '\\')) {
            throw new RuntimeException;
        }

        $error = 'Calendar host is not allowed.';
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $literal = trim($host, '[]');
        $isIp = filter_var($literal, FILTER_VALIDATE_IP) !== false;
        // Reject noncanonical forms that curl would interpret as IP literals.
        if (! $isIp && preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*\.?$/i', $host)) {
            throw new RuntimeException;
        }

        $addresses = $isIp ? [$literal] : $this->hosts->resolve($host);
        if ($addresses === []) {
            $error = 'Calendar host could not be resolved.';
            throw new RuntimeException;
        }

        $allowPrivate = (bool) config('statamic-booking.native.feeds.allow_private_hosts');
        $flags = $allowPrivate ? 0 : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE;
        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, $flags) || (! $allowPrivate && $this->isNat64($address))) {
                throw new RuntimeException;
            }
        }

        $error = 'Calendar request failed.';
        if (! defined('CURLOPT_RESOLVE')) {
            throw new RuntimeException;
        }

        if ($isIp) {
            return [];
        }

        $port = parse_url($url, PHP_URL_PORT) ?? 443;
        $ip = $addresses[0];
        $address = str_contains($ip, ':') ? '['.$ip.']' : $ip;

        return ["$host:$port:$address"];
    }

    /**
     * NAT64 gateways forward 64:ff9b::/96 (RFC 6052) and 64:ff9b:1::/48 (RFC 8215) to the IPv4 address
     * embedded in the low bits, which may be private, and PHP's range flags do not cover all of it.
     */
    private function isNat64(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false || strlen($packed) !== 16) {
            return false;
        }

        return str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\x00", 8))
            || str_starts_with($packed, "\x00\x64\xff\x9b\x00\x01");
    }

    private function validator(Response $response, string $header): ?string
    {
        $value = $response->header($header);

        return $value !== '' && strlen($value) <= 255 ? $value : null;
    }

    /** @return array{list<array{string, string}>, int, int} Busy spans, events read, events dropped. */
    private function parseBusy(string $body, CarbonImmutable $now): array
    {
        $parser = new CalendarParser;
        $calendar = $parser->parse($body);
        if (! $calendar instanceof VCalendar) {
            throw new RuntimeException;
        }

        $zone = new DateTimeZone(Schedule::current()->timezone);
        $start = $now->subDay()->setTimezone($zone);
        $end = $now->addDays(400)->setTimezone($zone);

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

        sort($spans);
        $merged = [];
        foreach ($spans as [$from, $to]) {
            $last = array_key_last($merged);
            if ($last !== null && $from < $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $to);
            } else {
                $merged[] = [$from, $to];
            }
        }

        return [$merged, $parser->eventsRead, $parser->eventsDropped + $dropped];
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
