<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

class MicrosoftReauthRequired extends MicrosoftException
{
    public function __construct()
    {
        parent::__construct(__('statamic-booking::cp.microsoft_reauth_hint'));
    }
}
