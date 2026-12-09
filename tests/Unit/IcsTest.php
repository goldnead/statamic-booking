<?php

namespace Goldnead\StatamicBooking\Tests\Unit;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Ics;
use Goldnead\StatamicBooking\Tests\TestCase;

class IcsTest extends TestCase
{
    public function test_escapes_text_and_folds_utf8_at_75_octets(): void
    {
        config(['app.url' => 'https://booking.example.test:8080']);
        $start = CarbonImmutable::parse('2026-12-08T10:00:00Z');
        $booking = new Booking([
            'external_id' => 'unique',
            'scheduled_at' => $start,
            'duration_minutes' => 30,
            'email' => 'guest@example.com',
        ]);
        $type = new EventType([
            'title' => str_repeat('Äöü', 40),
            'description' => "A;B,C\\D\r\nE\rF\nG",
            'location_type' => 'address',
            'location_value' => 'Ring 1, Berlin',
        ]);

        $ics = Ics::render($booking, $type, 'host@example.com', true, $start->subDay());
        $this->assertStringEndsWith("\r\n", $ics);
        $this->assertDoesNotMatchRegularExpression('/(?<!\r)\n|\r(?!\n)/', $ics);
        $this->assertStringContainsString("\r\n ", $ics);
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
        $unfolded = str_replace("\r\n ", '', $ics);
        $this->assertStringContainsString('SUMMARY:'.$type->title."\r\n", $unfolded);
        $this->assertStringContainsString('DESCRIPTION:A\;B\,C\\\\D\nE\nF\nG'."\r\n", $unfolded);
        $this->assertStringContainsString('LOCATION:Ring 1\, Berlin'."\r\n", $unfolded);
        $this->assertStringContainsString("UID:unique@booking.example.test\r\nSEQUENCE:1\r\nDTSTAMP:20261207T100000Z\r\nDTSTART:20261208T100000Z\r\nDTEND:20261208T103000Z\r\n", $unfolded);
        $this->assertStringContainsString("STATUS:CANCELLED\r\nORGANIZER:mailto:host@example.com\r\nATTENDEE:mailto:guest@example.com\r\n", $unfolded);
    }
}
