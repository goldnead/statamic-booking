<?php

namespace Goldnead\StatamicBooking\Native\Google;

use RuntimeException;

/**
 * A Google call that did not work. `retryable` says whether trying again later
 * can help (network, 5xx, rate limits) or not (rejected request, missing right).
 */
class GoogleException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = false, public readonly ?int $status = null, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }
}
