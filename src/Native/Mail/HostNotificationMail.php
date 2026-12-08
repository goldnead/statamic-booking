<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Illuminate\Mail\Mailables\Content;

class HostNotificationMail extends BookingMail
{
    public function build(): self
    {
        return $this->subject(__('statamic-booking::native.host_subject', ['title' => $this->title]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'statamic-booking::mail.host');
    }
}
