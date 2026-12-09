<?php

namespace Goldnead\StatamicBooking\Native\Feeds;

use Illuminate\Support\Facades\Log;
use Sabre\VObject\Node;
use Sabre\VObject\ParseException;
use Sabre\VObject\Parser\MimeDir;

class CalendarParser extends MimeDir
{
    /** VEVENT blocks met while parsing, including the ones dropped below. */
    public int $eventsRead = 0;

    /** VEVENT blocks dropped because a property could not be parsed. */
    public int $eventsDropped = 0;

    private ?bool $invalidEvent = null;

    /** @return Node|false */
    protected function parseLine($line)
    {
        if ($this->invalidEvent !== null || strcasecmp($line, 'BEGIN:VEVENT') !== 0) {
            return parent::parseLine($line);
        }

        $this->eventsRead++;
        $this->invalidEvent = false;
        try {
            $event = parent::parseLine($line);
            if ($this->eventHasInvalidProperty()) {
                $this->eventsDropped++;
                Log::debug('Skipping invalid booking calendar event.');

                return false;
            }

            return $event;
        } finally {
            $this->invalidEvent = null;
        }
    }

    private function eventHasInvalidProperty(): bool
    {
        return $this->invalidEvent === true;
    }

    protected function readProperty($line)
    {
        try {
            return parent::readProperty($line);
        } catch (ParseException $exception) {
            if ($this->invalidEvent === null) {
                throw $exception;
            }

            // Consume through END:VEVENT before discarding the malformed event.
            $this->invalidEvent = true;

            return false;
        }
    }
}
