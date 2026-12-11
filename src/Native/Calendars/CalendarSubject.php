<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\GroupSession;
use Goldnead\StatamicBooking\Models\Host;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * What one calendar event stands for, found by its *key*, the same for every provider.
 *
 * - a single booking: the key is its `external_id` (also the organiser's event of a collective booking);
 * - a group session: `session-{id}`, one event for all guests;
 * - every other participant of a collective booking: `{external_id}#{host_id}`, one event in that host's calendar.
 *
 * The host of a subject is the one whose target calendar the event goes to. {@see self::details()} says what the event
 * looks like, or null when there should be none (the booking is cancelled, the session is empty, the participant left).
 * A key whose booking or session no longer exists resolves to a subject without details, and to the default host
 * (`hostKnown` is false then: that host is only a stand-in and no account of it may be told about the event).
 */
final class CalendarSubject
{
    public const BOOKING = 'booking';

    public const SESSION = 'session';

    public const PARTICIPANT = 'participant';

    private const STANDING = [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED, Booking::STATUS_REQUESTED];

    private function __construct(
        public readonly string $key,
        public readonly string $kind,
        public readonly Host $host,
        public readonly ?Booking $booking,
        public readonly ?GroupSession $session,
        private readonly bool $applies,
        public readonly bool $hostKnown = true,
    ) {}

    public static function sessionKey(int $sessionId): string
    {
        return 'session-'.$sessionId;
    }

    public static function participantKey(string $externalId, int $hostId): string
    {
        return $externalId.'#'.$hostId;
    }

    /** The event of one booking itself (a single booking, the organiser of a collective one, or a guest of a group, which has none). */
    public static function forBooking(Booking $booking): self
    {
        return new self((string) $booking->external_id, self::BOOKING, self::hostOf($booking), $booking, null, true, $booking->host_id === null || $booking->host !== null);
    }

    public static function resolve(string $key): self
    {
        if (str_starts_with($key, 'session-')) {
            $session = GroupSession::query()->find((int) substr($key, 8));

            return self::forSession($key, $session);
        }

        if (! str_contains($key, '#')) {
            $booking = Booking::query()->where('external_id', $key)->first();

            return $booking === null
                ? new self($key, self::BOOKING, Host::default(), null, null, false, hostKnown: false)
                : self::forBooking($booking);
        }

        [$externalId, $hostId] = explode('#', $key, 2);
        $booking = Booking::query()->where('external_id', $externalId)->first();
        $host = ctype_digit($hostId) ? Host::query()->find((int) $hostId) : null;
        $applies = $booking !== null && $host !== null && self::participants($booking)->contains('id', $host->id);

        return new self($key, self::PARTICIPANT, $host ?? Host::default(), $booking, null, $applies, hostKnown: $host !== null);
    }

    /**
     * Every event this booking takes part in: the session event for a group guest, otherwise its own event plus one for
     * each participant of a collective booking other than the organiser.
     *
     * @return list<self>
     */
    public static function subjectsFor(Booking $booking): array
    {
        if ($booking->session_id !== null) {
            return [self::forSession(self::sessionKey((int) $booking->session_id), $booking->session)];
        }

        $subjects = [self::forBooking($booking)];
        foreach (self::participants($booking) as $host) {
            $subjects[] = new self(self::participantKey((string) $booking->external_id, $host->id), self::PARTICIPANT, $host, $booking, null, true);
        }

        return $subjects;
    }

    /**
     * Every key that belongs to these bookings, for what must go when they are pruned: their own, the participants' of a
     * collective booking and the session of a group guest.
     *
     * @param  list<string>  $externalIds
     * @return list<string>
     */
    public static function keysOfBookings(array $externalIds): array
    {
        $keys = $externalIds;
        if ($externalIds === []) {
            return $keys;
        }

        $bookings = Booking::query()->whereIn('external_id', $externalIds)->get();
        foreach ($bookings as $booking) {
            // The session event stays while a guest outside this prune still sits in the session.
            if ($booking->session_id !== null
                && ! Booking::query()->where('session_id', $booking->session_id)->whereNotIn('external_id', $externalIds)->exists()) {
                $keys[] = self::sessionKey((int) $booking->session_id);
            }
            foreach (self::participants($booking) as $host) {
                $keys[] = self::participantKey((string) $booking->external_id, $host->id);
            }
        }

        return $keys;
    }

    /** The host of an account row (Google, Microsoft, CalDAV): its own, else the default host. */
    public static function hostOfAccount(Model $account): Host
    {
        return ($account->getAttribute('host_id') === null ? null : Host::query()->find($account->getAttribute('host_id'))) ?? Host::default();
    }

    /** The booking whose Meet or Teams entry this event carries: only a single booking (or the organiser) has one. */
    public function conferenceBooking(): ?Booking
    {
        return $this->kind === self::BOOKING && $this->booking !== null && $this->booking->session_id === null ? $this->booking : null;
    }

    /**
     * What the event looks like for a provider, or null when there is none.
     *
     * @return array{summary: string, description: string, location: string|null, start: CarbonImmutable, end: CarbonImmutable, tentative: bool}|null
     */
    public function details(string $provider): ?array
    {
        return $this->kind === self::SESSION ? $this->sessionDetails($provider) : $this->bookingDetails($provider);
    }

    /** Whether the booking or session behind the key exists at all (a gone one only needs its event removed). */
    public function exists(): bool
    {
        return $this->kind === self::SESSION ? $this->session !== null : $this->booking !== null;
    }

    /** @return array{summary: string, description: string, location: string|null, start: CarbonImmutable, end: CarbonImmutable, tentative: bool}|null */
    private function bookingDetails(string $provider): ?array
    {
        $booking = $this->booking;
        if (! $this->applies || $booking === null || $booking->session_id !== null || isset($booking->meta['proposals'])) {
            return null;
        }

        $start = $booking->scheduled_at;
        if ($start === null || ! $booking->isNative() || $booking->isCancelled() || ! in_array($booking->status, self::STANDING, true)) {
            return null;
        }

        $requested = $booking->status === Booking::STATUS_REQUESTED;
        $start = $start->utc();

        return (new BookingEventDetails)->forBooking($booking, $requested, $provider, conferenceHere: $this->kind === self::BOOKING) + [
            'start' => $start,
            'end' => $start->addMinutes($booking->duration_minutes ?? 0),
            'tentative' => $requested,
        ];
    }

    /** @return array{summary: string, description: string, location: string|null, start: CarbonImmutable, end: CarbonImmutable, tentative: bool}|null */
    private function sessionDetails(string $provider): ?array
    {
        $session = $this->session;
        if ($session === null || $session->status !== GroupSession::STATUS_OPEN) {
            return null;
        }

        // Held guests do not count, like a single appointment that is still waiting for payment.
        // A list of subjects (the catch-up run) loads the guests of all its sessions at once; the filter is the same either way.
        $guests = $session->relationLoaded('bookings')
            ? $session->bookings->filter(fn (Booking $guest) => in_array($guest->status, self::STANDING, true) && $guest->cancelled_at === null && ! isset($guest->meta['proposals']))->sortBy('id')->values()
            : $session->bookings()->whereIn('status', self::STANDING)->whereNull('cancelled_at')->whereNull('meta->proposals')->orderBy('id')->get();
        if ($guests->isEmpty()) {
            return null;
        }

        $start = $session->starts_at->utc();
        $minutes = (int) $guests->max('duration_minutes');

        return (new BookingEventDetails)->forSession($session, $guests) + [
            'start' => $start,
            'end' => $start->addMinutes($minutes),
            'tentative' => $guests->every(fn (Booking $guest) => $guest->status === Booking::STATUS_REQUESTED),
        ];
    }

    private static function forSession(string $key, ?GroupSession $session): self
    {
        return new self($key, self::SESSION, $session === null ? Host::default() : $session->host, null, $session, $session !== null, hostKnown: $session !== null);
    }

    private static function hostOf(Booking $booking): Host
    {
        return $booking->host_id === null ? Host::default() : ($booking->host ?? Host::default());
    }

    /**
     * Everybody of a collective booking except the organiser, who has the booking's own event.
     *
     * @return Collection<int, Host>
     */
    private static function participants(Booking $booking): Collection
    {
        $organiser = self::hostOf($booking)->id;

        return $booking->hosts->reject(fn (Host $host) => $host->id === $organiser)->values();
    }
}
