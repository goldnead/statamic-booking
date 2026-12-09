<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Keeps the local copy of the host's busy times current (the read side of the Google connection). */
class GoogleSync
{
    /** One freebusy call covers at most this many days: the documented range limit is not known (see GoogleClient). */
    private const CHUNK_DAYS = 31;

    public function __construct(private readonly GoogleClient $client) {}

    /** Whether the busy times were fetched and stored. */
    public function refresh(GoogleConnection $connection): bool
    {
        if (! $connection->read_busy || $connection->status !== GoogleConnection::STATUS_CONNECTED) {
            return false;
        }

        $connection->forceFill(['attempted_at' => CarbonImmutable::now()])->save();

        try {
            $busy = $this->fetch($connection);
        } catch (GoogleException $e) {
            // The cached data stays valid until `max_age_minutes`, see GoogleHealth.
            $connection->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return false;
        } catch (Throwable $e) {
            report($e);
            $connection->forceFill(['last_error' => 'Unexpected error while reading Google Calendar.'])->save();

            return false;
        }

        $connection->forceFill(['busy' => $busy, 'fetched_at' => CarbonImmutable::now(), 'last_error' => null])->save();

        return true;
    }

    /**
     * Before a booking is made: the copy may be at most `$maxAgeSeconds` old. A failed attempt
     * is not repeated within 30 seconds (the guest is waiting, and Google may be down).
     */
    public function refreshStale(int $maxAgeSeconds = 60): void
    {
        $connection = GoogleConnection::current();
        if ($connection === null || ! $connection->read_busy || $connection->status !== GoogleConnection::STATUS_CONNECTED) {
            return;
        }

        $now = CarbonImmutable::now();
        if ($connection->fetched_at !== null && $connection->fetched_at >= $now->subSeconds($maxAgeSeconds)) {
            return;
        }

        if ($connection->attempted_at !== null && $connection->attempted_at > $now->subSeconds(30)) {
            return;
        }

        // Claimed before the call, as the feeds do, so parallel bookings do not all ask Google.
        $claimed = GoogleConnection::query()->whereKey($connection->id)
            ->where(fn ($query) => $query->whereNull('attempted_at')->orWhere('attempted_at', '<=', UtcDateTime::format($now->subSeconds(30))))
            ->toBase()->update(['attempted_at' => UtcDateTime::format($now)]);

        if ($claimed === 1) {
            $this->refresh($connection->refresh());
        }
    }

    /** @return list<array{string, string}> */
    private function fetch(GoogleConnection $connection): array
    {
        $from = CarbonImmutable::now()->utc()->subDay()->startOfDay();
        $end = $from->addDays($this->horizonDays())->addDay();
        $busy = [];

        for ($start = $from; $start < $end; $start = $start->addDays(self::CHUNK_DAYS)) {
            $until = $start->addDays(self::CHUNK_DAYS)->min($end);

            foreach ($this->client->freeBusy($connection, $start, $until) as [$busyFrom, $busyTo]) {
                $busy[] = [$busyFrom->toIso8601ZuluString(), $busyTo->toIso8601ZuluString()];
            }
        }

        // A period that crosses a chunk border arrives twice, cut in two: harmless for the slot maths.
        return $busy;
    }

    /** At least as far ahead as any active appointment type can be booked. */
    private function horizonDays(): int
    {
        $configured = max(1, (int) config('statamic-booking.native.google.horizon_days', 90));

        try {
            $longest = (int) EventType::query()->where('active', true)->max('max_days_ahead');
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not read the longest booking horizon.', ['exception' => $e->getMessage()]);
            $longest = 0;
        }

        return max($configured, $longest + 2);
    }
}
