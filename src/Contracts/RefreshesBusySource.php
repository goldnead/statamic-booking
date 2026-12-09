<?php

namespace Goldnead\StatamicBooking\Contracts;

/** Eine Belegt-Quelle, deren Cache unmittelbar vor einer Buchung aufgefrischt wird. */
interface RefreshesBusySource extends BusySource
{
    public function refreshStale(int $maxAgeSeconds): void;
}
