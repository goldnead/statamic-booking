<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Ics;
use Illuminate\Mail\Mailable;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Part\DataPart;

abstract class BookingMail extends Mailable
{
    public readonly string $title;

    public readonly ?string $appointment;

    public readonly string $bookingStatus;

    public readonly ?string $guestName;

    public readonly ?string $guestEmail;

    public function __construct(Booking $booking, EventType $type)
    {
        $this->title = $type->title;
        $this->appointment = $booking->scheduled_at?->copy()->setTimezone($booking->timezone ?? 'UTC')->format('Y-m-d H:i T');
        $this->bookingStatus = $booking->status;
        $this->guestName = $booking->name;
        $this->guestEmail = $booking->email;
    }

    protected ?string $calendarData = null;

    protected function calendar(Booking $booking, EventType $type, ?string $host, bool $cancelled = false): void
    {
        $this->calendarData = Ics::render($booking, $type, $host, $cancelled);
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
