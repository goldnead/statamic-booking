<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

use RuntimeException;

/**
 * A CalDAV call that did not work. `retryable` says whether trying again later can help (network, 5xx,
 * rate limits) or not (rejected request, missing right). The message is fixed text and the HTTP status,
 * never the server's answer and never a credential: it ends up in the CP and in the log.
 */
class CalDavException extends RuntimeException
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
