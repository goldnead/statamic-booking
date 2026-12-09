<?php

namespace Goldnead\StatamicBooking\Native\Conference;

use Closure;

/**
 * A shared time limit for the immediate attempt after a booking commits: the guest's request must not wait
 * for several provider timeouts one after the other (token, then meeting, then link). While a budget runs,
 * every HTTP client asks {@see self::timeout()} for its timeout, which is the smaller of the configured one
 * and what is left. Once nothing is left the next call is not even sent.
 */
final class ConferenceBudget
{
    public const SECONDS = 5;

    private static ?float $deadline = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function within(int $seconds, Closure $callback): mixed
    {
        $previous = self::$deadline;
        self::$deadline = microtime(true) + $seconds;

        try {
            return $callback();
        } finally {
            self::$deadline = $previous;
        }
    }

    public static function active(): bool
    {
        return self::$deadline !== null;
    }

    /** The timeout in seconds for one request: whole seconds while at least a second is left, else the rest as a fraction. */
    public static function timeout(int $configured): int|float
    {
        if (self::$deadline === null) {
            return $configured;
        }

        $left = self::$deadline - microtime(true);
        if ($left <= 0.05) {
            throw new ConferenceBudgetExceeded('The time for the immediate meeting attempt ran out.');
        }

        // Below one second the rest itself is the limit (a whole second would run past the budget).
        if ($left < 1) {
            return min((float) $configured, round($left, 3));
        }

        return min($configured, (int) ceil($left));
    }
}
