<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LengthException;
use RuntimeException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Property\ICalendar\DateTime;
use Sabre\VObject\Reader;
use Throwable;

class FeedFetcher
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    public function refresh(Feed $feed): void
    {
        $this->refreshFeed($feed);
    }

    public function refreshStale(int $maxAgeSeconds = 60): void
    {
        $deadline = hrtime(true) + 10_000_000_000;
        $cutoff = CarbonImmutable::now()->subSeconds($maxAgeSeconds);

        $feeds = Feed::query()->where('active', true)
            ->where(fn ($query) => $query->whereNull('fetched_at')->orWhere('fetched_at', '<', $cutoff))
            ->lazyById();

        foreach ($feeds as $feed) {
            if (hrtime(true) >= $deadline) {
                break;
            }

            $this->refreshFeed($feed, $deadline);
        }
    }

    private function refreshFeed(Feed $feed, ?int $deadline = null): void
    {
        $url = null;
        $address = null;
        $error = 'Calendar request failed.';

        try {
            $address = $feed->url;
            $url = preg_replace('~^webcal://~i', 'https://', $address);
            if (! preg_match('~^https?://~i', $url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
                $error = 'Invalid HTTP(S) calendar address.';
                throw new RuntimeException;
            }

            $response = $this->download($url, $feed, $deadline);
            if ($response === null) {
                return;
            }

            if ($response->status() === 304) {
                $feed->update(['fetched_at' => CarbonImmutable::now()]);

                return;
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
                return;
            }

            $error = 'Invalid or unsupported iCalendar data.';
            $busy = $this->parseBusy($body, CarbonImmutable::now());

            if ($deadline !== null && hrtime(true) >= $deadline) {
                return;
            }
        } catch (Throwable $exception) {
            if ($exception instanceof LengthException) {
                $error = 'Calendar response exceeds 5 MB.';
            }

            $feed->update(['last_error' => $error]);
            $addresses = array_filter([$address, $url]);
            Log::warning('Booking calendar refresh failed.', [
                'feed_id' => $feed->id,
                'label' => str_replace($addresses, '[redacted]', $feed->label),
            ]);

            return;
        }

        $feed->update([
            'busy' => $busy,
            'fetched_at' => CarbonImmutable::now(),
            'last_error' => null,
            'etag' => $this->validator($response, 'ETag'),
            'last_modified' => $this->validator($response, 'Last-Modified'),
        ]);
    }

    private function download(string $url, Feed $feed, ?int $deadline): ?Response
    {
        $headers = array_filter([
            'If-None-Match' => $feed->etag,
            'If-Modified-Since' => $feed->last_modified,
        ], fn (?string $value) => $value !== null && $value !== '');

        $retry = true;
        while (true) {
            $timeout = $deadline === null ? 8.0 : min(8.0, ($deadline - hrtime(true)) / 1e9);
            if ($timeout < 0.001) {
                return null;
            }

            try {
                $response = Http::withHeaders($headers)->timeout($timeout)->withoutRedirecting()
                    ->withOptions([
                        'decode_content' => false,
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

            if ($response->successful() || $response->status() === 304 || ! $retry) {
                return $response;
            }

            $retry = false;
        }
    }

    private function validator(Response $response, string $header): ?string
    {
        $value = $response->header($header);

        return $value !== '' && strlen($value) <= 255 ? $value : null;
    }

    /** @return list<array{string, string}> */
    private function parseBusy(string $body, CarbonImmutable $now): array
    {
        $calendar = Reader::read($body);
        if (! $calendar instanceof VCalendar) {
            throw new RuntimeException;
        }

        $zone = new DateTimeZone(Schedule::current()->timezone);
        $start = $now->subDay()->setTimezone($zone);
        $end = $now->addDays(400)->setTimezone($zone);

        foreach ($calendar->select('VEVENT') as $event) {
            if (! $event instanceof VEvent) {
                continue;
            }

            // A cancellation can identify the original occurrence without a DTSTART.
            if (! $event->__isset('DTSTART') && strtoupper((string) $event->__get('STATUS')) === 'CANCELLED') {
                $recurrenceId = $event->__get('RECURRENCE-ID');
                if (! $recurrenceId instanceof DateTime) {
                    $calendar->remove($event);

                    continue;
                }

                $date = clone $recurrenceId;
                $date->name = 'DTSTART';
                $event->add($date);
            }

            // Expand DATE values without DST so multi-day series preserve their length.
            // Attach the schedule zone to floating times before expanding in UTC.
            foreach ($event->children() as $property) {
                if ($property instanceof DateTime && $property->hasTime() && $property->isFloating()) {
                    $property['TZID'] = $zone->getName();
                }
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
        }

        $spans = [];
        $expanded = $calendar->expand($start->utc()->subDay(), $end->utc()->addDay());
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

        return $merged;
    }
}
