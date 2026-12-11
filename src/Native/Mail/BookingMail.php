<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Integrations\EmailTemplates\BookingTemplates;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Goldnead\StatamicBooking\Native\Ics;
use Goldnead\StatamicBooking\Native\TypeSnapshot;
use Goldnead\StatamicBooking\Support\Language;
use Illuminate\Mail\Mailable;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Part\DataPart;

abstract class BookingMail extends Mailable
{
    public readonly string $title;

    /** Machine-readable local time (also the `start_local` placeholder of mail templates): `2026-12-10 14:30 CET`. */
    public readonly ?string $appointment;

    /** The same moment written for a reader in the language of the booking. */
    public readonly ?string $appointmentText;

    /** The language of the booking. The mail is rendered in it (`BookingMailer` sets the locale), and texts made in the constructor use it explicitly. */
    public readonly string $language;

    public readonly string $bookingStatus;

    public readonly ?string $guestName;

    public readonly ?string $guestEmail;

    /** Handle of the event type: a template named `booking-<kind>-<handle>` takes the place of `booking-<kind>` for this type. */
    public readonly string $typeHandle;

    private ?string $mailGroup = null;

    /** The booking's external id, handed to the host app's variable provider ({@see BookingTemplates::variablesUsing()}). */
    public readonly string $bookingRef;

    /** Optional reason given when the booking was cancelled (plain text). */
    public readonly ?string $cancelReason;

    public readonly string $timezone;

    public readonly ?string $location;

    /** @var list<array{handle: string, label: string, value: string|int|float|bool}> */
    public readonly array $answers;

    public function __construct(Booking $booking, EventType $type)
    {
        $this->typeHandle = (string) $type->handle;
        $this->bookingRef = (string) $booking->external_id;
        $type = $booking->snapshot($type) ?? $type;
        $this->mailGroup = $type->mail_group;
        $this->title = $type->title;
        $this->appointment = $booking->scheduled_at?->copy()->setTimezone($booking->timezone ?? 'UTC')->format('Y-m-d H:i T');
        $this->language = Language::forBooking($booking);
        $this->appointmentText = $booking->scheduled_at?->copy()->setTimezone($booking->timezone ?? 'UTC')
            ->locale($this->language)->isoFormat(__('statamic-booking::native.mail_date', [], $this->language));
        $this->bookingStatus = $booking->status;
        $this->guestName = $booking->name;
        $this->guestEmail = $booking->email;
        $this->timezone = $booking->timezone ?? 'UTC';
        $this->location = Conference::location($booking, $type);
        $this->cancelReason = is_string($booking->meta['cancel_reason'] ?? null) ? $booking->meta['cancel_reason'] : null;
        $this->answers = TypeSnapshot::answers($booking);
    }

    /**
     * @param  array<string, string|null>  $variables  more placeholders for the template, e.g. `meeting_url`
     */
    protected function template(string $kind, string $subject, string $fallbackView, ?string $manageUrl = null, ?string $notice = null, array $variables = [], string $extraHtml = ''): static
    {
        $template = BookingTemplates::render($kind, $subject, $variables + [
            'name' => $this->guestName,
            'first_name' => $this->firstName(),
            'email' => $this->guestEmail,
            'event_type' => $this->title,
            'start_local' => $this->appointment,
            'start_text' => $this->appointmentText,
            'timezone' => $this->timezone,
            // Empty for Europe/Berlin (the German default needs no note), else " (America/New_York)".
            'timezone_note' => $this->timezone === 'Europe/Berlin' ? '' : ' ('.$this->timezone.')',
            'location' => $this->location,
            // The place as a link (only a real http(s) address) or as plain text (a street, a room): a template puts a
            // button on the first and a line `Ort: …` on the second, and the line that stays empty falls away.
            'location_url' => $this->locationIsUrl() ? $this->location : '',
            'location_text' => $this->locationIsUrl() ? '' : (string) $this->location,
            'booking_url' => route('statamic-booking.native.embed', ['type' => $this->typeHandle]),
            'reason_text' => (string) ($this->cancelReason ?? ''),
            'manage_url' => $manageUrl,
            'status' => __('statamic-booking::native.status_'.$this->bookingStatus, [], $this->language),
        ], $this->typeHandle, $this->bookingRef, $this->mailGroup);

        if ($template !== null) {
            $body = $template['body'];
            $extra = ($template['hasProposalButtons'] ? '' : $extraHtml).($notice === null ? '' : '<p>'.e($notice).'</p>');
            $rows = [];
            if (in_array($kind, ['host', 'cancelled-host'], true)) {
                $rows[__('statamic-booking::native.row_name', [], $this->language)] = e((string) $this->guestName);
                $rows[__('statamic-booking::native.row_email', [], $this->language)] = e((string) $this->guestEmail);
                $rows[__('statamic-booking::native.row_status', [], $this->language)] = e(__('statamic-booking::native.status_'.$this->bookingStatus, [], $this->language));
            }
            if ($this->answers !== [] && ! $template['own'] && in_array($kind, ['confirmed', 'requested', 'host'], true)) {
                foreach ($this->answers as $answer) {
                    $rows[$answer['label']] = nl2br(e(TypeSnapshot::answerText($answer['value'], $this->language)));
                }
            }
            if ($rows !== []) {
                $extra .= '<dl>';
                foreach ($rows as $label => $value) {
                    $extra .= '<dt>'.e((string) $label).'</dt><dd>'.$value.'</dd>';
                }
                $extra .= '</dl>';
            }
            if ($extra !== '') {
                // A layout can say where this goes (inside its content cell) with the comment below; without it the
                // text goes before the closing body tag, as before.
                $marker = '<!--booking-extra-->';
                $closingTag = strripos($body, '</body>');
                $body = match (true) {
                    str_contains($body, $marker) => str_replace($marker, $extra, $body),
                    $closingTag === false => $body.$extra,
                    default => substr_replace($body, $extra, $closingTag, 0),
                };
            }

            $this->html($body);
        } else {
            $this->markdown($fallbackView);
        }

        return $this->subject($template['subject'] ?? $subject);
    }

    private function locationIsUrl(): bool
    {
        return is_string($this->location) && preg_match('#^https?://\S+$#i', trim($this->location)) === 1;
    }

    /** First word of the guest's name; "du" in German so "Hallo {{ first_name }}," reads right, empty in other languages (the template tidies the space). */
    private function firstName(): string
    {
        $first = preg_split('/\s+/u', trim((string) $this->guestName), 2)[0] ?? '';

        return $first !== '' ? $first : ($this->language === 'de' ? 'du' : '');
    }

    protected ?string $calendarData = null;

    protected function calendar(Booking $booking, EventType $type, ?string $host, bool $cancelled = false, int $sequence = 0): void
    {
        $this->calendarData = Ics::render($booking, $type, $host, $cancelled, sequence: $sequence);
    }

    protected function calendarMime(string $method): void
    {
        $this->withSymfonyMessage(function (Email $message) use ($method): void {
            // Symfony expects a bare media type when Laravel attaches the data.
            // Set the calendar parameters on the MIME part as separate values.
            $message->addPart(new class($this->calendarData ?? '', $method) extends DataPart
            {
                public function __construct(string $data, private readonly string $method)
                {
                    parent::__construct($data, 'booking.ics', 'text/calendar');
                }

                public function getPreparedHeaders(): Headers
                {
                    $headers = parent::getPreparedHeaders();
                    $headers->setHeaderParameter('Content-Type', 'method', $this->method);
                    $headers->setHeaderParameter('Content-Type', 'charset', 'UTF-8');

                    return $headers;
                }
            });
        });
    }
}
