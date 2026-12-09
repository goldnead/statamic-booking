<?php

namespace Goldnead\StatamicBooking\Native;

use RuntimeException;

class SingleLinkUnavailableException extends RuntimeException
{
    public function __construct(public readonly string $reason = 'unavailable')
    {
        parent::__construct(__('statamic-booking::native.once_'.$reason));
    }
}
