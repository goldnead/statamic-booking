<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use RuntimeException;

class MicrosoftException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable = false,
        public readonly ?int $status = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
