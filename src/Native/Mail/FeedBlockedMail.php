<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;

/** Tells the host that a calendar feed keeps online booking closed. Carries no calendar address. */
class FeedBlockedMail extends Mailable
{
    public function __construct(
        public readonly string $label,
        public readonly ?string $since,
        public readonly ?string $lastError,
        public readonly string $calendarUrl,
    ) {}

    public function build(): self
    {
        // The subject is a header line, so the label may not bring a line break along.
        $label = trim((string) preg_replace('/\s+/u', ' ', $this->label));

        return $this->subject(__('statamic-booking::native.feed_blocked_subject', ['label' => $label]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'statamic-booking::mail.feed-blocked');
    }
}
