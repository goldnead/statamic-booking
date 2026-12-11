<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;

class BookingProposedMail extends BookingMail
{
    /** @var list<array{label: string, url: string}> */
    public readonly array $choices;

    public ?string $declineUrl = null;

    public readonly string $bookingUrl;

    public function __construct(Booking $booking, EventType $type, string $token, public readonly string $note)
    {
        parent::__construct($booking, $type);
        $format = __('statamic-booking::native.mail_date', [], $this->language);
        $choices = [];
        foreach ($booking->meta['proposals'] as $choice => $value) {
            $choices[] = [
                'label' => CarbonImmutable::parse($value)->setTimezone($this->timezone)->locale($this->language)->isoFormat($format).' ('.$this->timezone.')',
                'url' => route('statamic-booking.native.confirm-proposal', ['token' => $token, 'choice' => $choice]),
            ];
        }
        $this->choices = $choices;
        $this->bookingUrl = route('statamic-booking.native.embed', ['type' => $this->typeHandle, 'lang' => $this->language]);
        $this->declineUrl = route('statamic-booking.native.confirm-decline-proposals', ['token' => $token]);
    }

    public function build(): self
    {
        $variables = ['reason_text' => $this->note, 'decline_url' => $this->declineUrl ?? $this->bookingUrl];
        for ($number = 1; $number <= 3; $number++) {
            $variables["proposal_{$number}_text"] = $this->choices[$number - 1]['label'] ?? '';
            $variables["proposal_{$number}_url"] = $this->choices[$number - 1]['url'] ?? '';
        }

        $buttons = '';
        foreach ($this->choices as $choice) {
            $buttons .= '<p><a style="display:inline-block;padding:10px 16px;background:#1f2937;color:#fff;border-radius:4px" href="'.e($choice['url']).'">'.e($choice['label']).'</a></p>';
        }

        return $this->template(
            'proposed',
            __('statamic-booking::native.proposed_mail', ['title' => $this->title]),
            'statamic-booking::mail.proposed',
            variables: $variables,
            extraHtml: $buttons.'<p><a href="'.e($this->declineUrl ?? $this->bookingUrl).'">'.e(__('statamic-booking::native.proposal_none', [], $this->language)).'</a></p>',
        );
    }
}
