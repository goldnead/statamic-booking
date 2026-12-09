<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\CalendarWriter;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Illuminate\Contracts\Queue\ShouldQueue;

class CalDavWriter implements CalendarWriter
{
    public function __construct(private readonly CalDavEventSync $events) {}

    public function key(): string
    {
        return 'caldav';
    }

    public function selected(?Host $host = null): ?array
    {
        $entry = CalDavCalendarEntry::selected($host);

        return $entry === null ? null : [
            'id' => $entry->id, 'provider' => $this->key(), 'account' => $entry->account->displayName(), 'calendar' => $entry->label(),
        ];
    }

    public function hostOf(int $id): Host
    {
        if (! CalDavConnection::tablesExist()) {
            return Host::default();
        }

        return CalendarSubject::hostOfAccount(CalDavCalendarEntry::query()->with('account')->findOrFail($id)->account);
    }

    public function select(?int $id, ?Host $host = null): void
    {
        if (! CalDavConnection::tablesExist()) {
            return;
        }

        if ($id !== null) {
            $entry = CalDavCalendarEntry::query()->whereHas('account')->with('account')->findOrFail($id);
            $host = CalendarSubject::hostOfAccount($entry->account);
            $entry->update(['is_target' => true]);
        }

        // Only this host's other targets go: the targets of other hosts stay.
        CalDavCalendarEntry::query()->where('is_target', true)->when($id !== null, fn ($query) => $query->whereKeyNot($id))
            ->whereHas('account', fn ($query) => $query->forHost(TargetCalendar::host($host)))
            ->update(['is_target' => false]);
    }

    public function writes(?Host $host = null): bool
    {
        return CalDavCalendarEntry::writes($host);
    }

    public function catchUpSince(?Host $host = null): ?CarbonImmutable
    {
        return CalDavCalendarEntry::target($host)?->account->catch_up_since;
    }

    public function job(string $key): ShouldQueue
    {
        return new SyncCalDavEvent($key);
    }

    public function hasMapping(string $key): bool
    {
        return CalDavConnection::tablesExist() && CalDavEvent::query()->where('booking_external_id', $key)->exists();
    }

    public function mappedBookings(): iterable
    {
        if (CalDavConnection::tablesExist()) {
            foreach (CalDavEvent::query()->select('id', 'booking_external_id')->lazyById() as $mapping) {
                yield $mapping->booking_external_id;
            }
        }
    }

    public function remove(string $key): void
    {
        if (CalDavConnection::tablesExist()) {
            $this->events->removePrevious($key);
        }
    }

    public function forget(array $externalIds): void
    {
        if ($externalIds !== [] && CalDavConnection::tablesExist()) {
            CalDavEvent::query()->whereIn('booking_external_id', CalendarSubject::keysOfBookings($externalIds))->delete();
        }
    }
}
