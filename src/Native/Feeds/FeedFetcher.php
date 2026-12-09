<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Feed;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LengthException;
use RuntimeException;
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
            $now = CarbonImmutable::now();
            [$busy, $read, $dropped] = (new IcsBusy)->parse($body, $now->subDay(), $now->addDays(400), [], $feed->hostTimezone());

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
        return (new HostGuard($this->hosts))->pin($url, $error);
    }

    private function validator(Response $response, string $header): ?string
    {
        $value = $response->header($header);

        return $value !== '' && strlen($value) <= 255 ? $value : null;
    }
}
