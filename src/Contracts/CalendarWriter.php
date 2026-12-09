<?php

namespace Goldnead\StatamicBooking\Contracts;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\Calendars\CalendarCatchUp;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Writes the appointments of a host to one kind of external calendar.
 *
 * Every host has exactly one target calendar across all writers. Where a method takes a host, no host means the
 * default host, so callers and tests with a single host stay as they are.
 *
 * What a calendar event stands for is a *key*: the `external_id` of a single booking (and of the organiser's event of a
 * collective booking), `session-{id}` for a group session, `{external_id}#{host_id}` for every other participant of a
 * collective booking. See {@see CalendarSubject}.
 */
interface CalendarWriter
{
    public function key(): string;

    /**
     * Gespeicherte Zielauswahl des Gastgebers, auch wenn das Konto gerade neu verbunden werden muss.
     *
     * @return array{id: int, provider: string, account: string|null, calendar: string}|null
     */
    public function selected(?Host $host = null): ?array;

    /**
     * Setzt die Markierung dieses Anbieters unter der gemeinsamen Sperre. Nimmt nur die anderen Ziele desselben
     * Gastgebers zurück: bei einer Kalender-Id der Gastgeber des Kontos, bei `null` der angegebene (sonst der Standard).
     */
    public function select(?int $id, ?Host $host = null): void;

    /** The host whose calendar an entry is: the host of its account (the default host for an account without one). */
    public function hostOf(int $id): Host;

    public function writes(?Host $host = null): bool;

    /**
     * Since when the target account of this host is new (null: not, or it has no target): the bookings made before that moment
     * are not written into it until the host asks for them. {@see CalendarCatchUp::since()}
     */
    public function catchUpSince(?Host $host = null): ?CarbonImmutable;

    public function job(string $key): ShouldQueue;

    /** Ob es für diesen Schlüssel schon eine Zuordnung (einen geschriebenen Kalendereintrag) bei diesem Anbieter gibt. */
    public function hasMapping(string $key): bool;

    /** @return iterable<string> Schlüssel mit einer Zuordnung bei diesem Anbieter. */
    public function mappedBookings(): iterable;

    public function remove(string $key): void;

    /**
     * Löscht nur die Zuordnungen (samt gespeicherter Anfrage) zu Buchungen, die es nicht mehr gibt.
     * Der Kalendereintrag beim Anbieter bleibt unberührt. Gegeben sind Buchungs-External-Ids; gelöscht werden auch
     * die Schlüssel der Kollektiv-Beteiligten (`{external_id}#{host_id}`) dieser Buchungen.
     *
     * @param  list<string>  $externalIds
     */
    public function forget(array $externalIds): void;
}
