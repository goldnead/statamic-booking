<?php

namespace Goldnead\StatamicBooking\Native\Conference;

use RuntimeException;

/** A Zoom call that did not work. `retryable` says whether trying again later can help (network, 5xx, 429). */
class ZoomException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = false, public readonly ?int $status = null, public readonly bool $configuration = false, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }
}
