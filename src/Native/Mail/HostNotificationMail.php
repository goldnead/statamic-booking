<?php

namespace Goldnead\StatamicBooking\Native\Mail;

class HostNotificationMail extends BookingMail
{
    public function build(): self
    {
        return $this->template('host', __('statamic-booking::native.host_subject', ['title' => $this->title]), 'statamic-booking::mail.host');
    }
}
