<?php

namespace Goldnead\StatamicBooking\Contracts;

use Illuminate\Contracts\Queue\ShouldQueue;

interface CalendarWriter
{
    public function key(): string;

    /**
     * Gespeicherte Zielauswahl, auch wenn das Konto gerade neu verbunden werden muss.
     *
     * @return array{id: int, provider: string, account: string|null, calendar: string}|null
     */
    public function selected(): ?array;

    /** Setzt die Markierung dieses Anbieters unter der gemeinsamen Sperre. */
    public function select(?int $id): void;

    public function writes(): bool;

    public function job(string $externalId): ShouldQueue;

    /** @return iterable<string> Buchungen mit einer Zuordnung bei diesem Anbieter. */
    public function mappedBookings(): iterable;

    public function remove(string $externalId): void;
}
