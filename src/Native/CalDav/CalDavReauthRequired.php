<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

/** The server no longer accepts the stored login: only a new password helps. */
class CalDavReauthRequired extends CalDavException
{
    public function __construct(?int $status = 401)
    {
        parent::__construct(__('statamic-booking::cp.caldav_reauth_hint'), retryable: false, status: $status);
    }
}
