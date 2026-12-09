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

    /** Ob es für diese Buchung schon eine Zuordnung (einen geschriebenen Kalendereintrag) bei diesem Anbieter gibt. */
    public function hasMapping(string $externalId): bool;

    /** @return iterable<string> Buchungen mit einer Zuordnung bei diesem Anbieter. */
    public function mappedBookings(): iterable;

    public function remove(string $externalId): void;

    /**
     * Löscht nur die Zuordnungen (samt gespeicherter Anfrage) zu Buchungen, die es nicht mehr gibt.
     * Der Kalendereintrag beim Anbieter bleibt unberührt.
     *
     * @param  list<string>  $externalIds
     */
    public function forget(array $externalIds): void;
}
