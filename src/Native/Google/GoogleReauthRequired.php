<?php

namespace Goldnead\StatamicBooking\Native\Google;

/** The refresh token is gone (revoked, expired, replaced): only a new consent helps. */
class GoogleReauthRequired extends GoogleException
{
    public function __construct(string $message = 'Google no longer accepts the stored authorisation. Connect the calendar again.')
    {
        parent::__construct($message, retryable: false, status: 400, reason: 'invalid_grant');
    }
}
