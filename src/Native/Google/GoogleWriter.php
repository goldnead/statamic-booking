<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\CalendarWriter;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Illuminate\Contracts\Queue\ShouldQueue;

class GoogleWriter implements CalendarWriter
{
    public function __construct(private readonly GoogleEventSync $events) {}

    public function key(): string
    {
        return 'google';
    }

    public function selected(?Host $host = null): ?array
    {
        $entry = GoogleCalendarEntry::selected($host);

        return $entry === null ? null : [
            'id' => $entry->id, 'provider' => $this->key(), 'account' => $entry->account->email, 'calendar' => $entry->label(),
        ];
    }

    public function hostOf(int $id): Host
    {
        if (! GoogleConnection::tablesExist()) {
            return Host::default();
        }

        return CalendarSubject::hostOfAccount(GoogleCalendarEntry::query()->with('account')->findOrFail($id)->account);
    }

    public function select(?int $id, ?Host $host = null): void
    {
        if (! GoogleConnection::tablesExist()) {
            return;
        }

        if ($id !== null) {
            $entry = GoogleCalendarEntry::query()->whereHas('account')->with('account')->findOrFail($id);
            $host = CalendarSubject::hostOfAccount($entry->account);
            $entry->update(['is_target' => true]);
        }

        // Only this host's other targets go: the targets of other hosts stay.
        GoogleCalendarEntry::query()->where('is_target', true)->when($id !== null, fn ($query) => $query->whereKeyNot($id))
            ->whereHas('account', fn ($query) => $query->forHost(TargetCalendar::host($host)))
            ->update(['is_target' => false]);
    }

    public function writes(?Host $host = null): bool
    {
        return GoogleCalendarEntry::writes($host);
    }

    public function catchUpSince(?Host $host = null): ?CarbonImmutable
    {
        return GoogleCalendarEntry::target($host)?->account->catch_up_since;
    }

    public function job(string $key): ShouldQueue
    {
        return new SyncGoogleEvent($key);
    }

    public function hasMapping(string $key): bool
    {
        return GoogleConnection::tablesExist() && GoogleEvent::query()->where('booking_external_id', $key)->exists();
    }

    public function mappedBookings(): iterable
    {
        if (GoogleConnection::tablesExist()) {
            foreach (GoogleEvent::query()->select('id', 'booking_external_id')->lazyById() as $mapping) {
                yield $mapping->booking_external_id;
            }
        }
    }

    public function remove(string $key): void
    {
        if (GoogleConnection::tablesExist()) {
            $this->events->removePrevious($key);
        }
    }

    public function forget(array $externalIds): void
    {
        if ($externalIds !== [] && GoogleConnection::tablesExist()) {
            GoogleEvent::query()->whereIn('booking_external_id', CalendarSubject::keysOfBookings($externalIds))->delete();
        }
    }
}
