<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\CalDav\CalDavClient;
use Goldnead\StatamicBooking\Native\CalDav\CalDavException;
use Goldnead\StatamicBooking\Native\CalDav\CalDavHealth;
use Goldnead\StatamicBooking\Native\CalDav\CalDavSync;
use Goldnead\StatamicBooking\Native\CalDav\CalDavWriter;
use Goldnead\StatamicBooking\Native\Calendars\CalendarCatchUp;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Statamic\Http\Controllers\CP\CpController;
use Throwable;

/**
 * Connect CalDAV accounts (iCloud with an app-specific password, Fastmail, Nextcloud, any server), choose
 * their calendars and remove them again.
 *
 * Several accounts can be connected. Each lists its calendars: ticked ones close the slots they cover,
 * exactly one (shared with Google and Microsoft) receives the bookings as events.
 *
 * Everything here needs `manage booking setup`: the connection decides which calendars the host's
 * availability is read from and written to. The password is only ever received here and stored encrypted:
 * no answer of this controller contains it.
 */
class CalDavController extends CpController
{
    public function index()
    {
        $this->authorize('manage booking setup');

        $title = __('statamic-booking::cp.caldav');
        if ($setup = Setup::guard($title, (new CalDavConnection)->getTable(), (new CalDavCalendarEntry)->getTable(), (new CalDavEvent)->getTable())) {
            return $setup;
        }

        $accounts = CalDavConnection::accounts()->load('calendars');
        $defaultHostId = Host::default()->id;

        return Inertia::render('statamic-booking::CalDav/Index', [
            'title' => $title,
            'hosts' => Host::choices(),
            'currentTarget' => TargetCalendar::current(),
            'hostTargets' => TargetCalendar::perHost(),
            'presets' => $this->presets(),
            'accounts' => $accounts->map(fn (CalDavConnection $account) => [
                'id' => $account->id,
                'hostId' => $account->host_id ?? $defaultHostId,
                'name' => $account->displayName(),
                'username' => $account->username,
                'serverUrl' => $account->server_url,
                'status' => $account->status,
                'lastError' => $account->last_error,
                'connectedAt' => $account->connected_at?->toIso8601String(),
                'writeError' => $account->write_error,
                'writeFailedAt' => $account->write_failed_at?->toIso8601String(),
                'urls' => [
                    'host' => cp_route('booking.accounts.host', ['provider' => 'caldav', 'account' => $account->id]),
                    'refresh' => cp_route('booking.caldav.calendars.refresh', $account->id),
                    'disconnect' => cp_route('booking.caldav.disconnect', $account->id),
                ],
                'calendars' => $account->calendars->map(function (CalDavCalendarEntry $entry) use ($account) {
                    $entry->setRelation('account', $account);

                    return [
                        'id' => $entry->id,
                        'summary' => $entry->label(),
                        'writable' => $entry->writable,
                        'readBusy' => $entry->read_busy,
                        'isTarget' => $entry->is_target,
                        'healthReason' => CalDavHealth::reason($entry),
                        'fetchedAt' => $entry->fetched_at?->toIso8601String(),
                        'lastError' => $entry->last_error,
                    ];
                })->values(),
            ])->values(),
            'eventCount' => $accounts->isEmpty() ? 0 : CalDavEvent::query()->count(),
            'waiting' => CalendarCatchUp::waiting(app(CalDavWriter::class), CalDavCalendarEntry::targets()),
            'urls' => [
                'store' => cp_route('booking.caldav.store'),
                'update' => cp_route('booking.caldav.update'),
                'resync' => cp_route('booking.caldav.resync'),
            ],
        ]);
    }

    /**
     * Add an account, or give an existing one (same server and user) a new password.
     * The login is tried first: only an account the server accepts is saved.
     */
    public function store(Request $request, CalDavClient $client, CalDavSync $sync): RedirectResponse
    {
        $this->authorize('manage booking setup');

        $values = $request->validate([
            'label' => ['nullable', 'string', 'max:120'],
            'server_url' => ['required', 'string', 'max:500', 'regex:~^https://[^\s\\\\]+$~i'],
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:500'],
        ]);

        $server = trim($values['server_url']);
        $probe = new CalDavConnection(['server_url' => $server, 'username' => $values['username'], 'password' => $values['password']]);

        try {
            $listed = $client->listCalendars($probe);
        } catch (CalDavException $e) {
            // Fixed text and the HTTP status: nothing the server said, never the password.
            return back()->with('error', __('statamic-booking::cp.caldav_connect_failed', ['error' => $e->getMessage()]));
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', __('statamic-booking::cp.caldav_connect_failed', ['error' => __('statamic-booking::cp.caldav_unexpected_error')]));
        }

        $account = DB::transaction(function () use ($server, $values, $probe, $sync, $listed): CalDavConnection {
            $account = CalDavConnection::query()->where('server_url', $server)->where('username', $values['username'])->first()
                ?? new CalDavConnection;
            if (! $account->exists && CalendarCatchUp::supported($account)) {
                // The bookings that exist now are not written into this calendar on their own (see `resync`).
                $account->forceFill(['catch_up_since' => CarbonImmutable::now()]);
            }
            $account->fill([
                'label' => ($values['label'] ?? '') === '' ? null : $values['label'],
                'server_url' => $server,
                'username' => $values['username'],
                'password' => $values['password'],
                'principal_url' => $probe->principal_url,
                'home_url' => $probe->home_url,
                'status' => CalDavConnection::STATUS_CONNECTED,
                'connected_at' => CarbonImmutable::now(),
                'last_error' => null,
            ])->save();
            $sync->storeCalendars($account, $listed);

            return $account;
        });

        Artisan::call('statamic:booking:caldav', ['--skip-calendar-list' => true]);

        return $this->answer(redirect(cp_route('booking.caldav.index')), 'statamic-booking::cp.caldav_connected');
    }

    /** The ticks and the target calendar of all accounts, saved together. */
    public function update(Request $request): RedirectResponse
    {
        $this->authorize('manage booking setup');

        $entries = CalDavCalendarEntry::query()->with('account')->get()->keyBy('id');
        abort_if($entries->isEmpty(), 404);

        $values = $request->validate([
            'read' => ['present', 'array'],
            'read.*' => ['integer', Rule::in($entries->keys()->all())],
            'target' => ['nullable', 'integer', Rule::in($entries->keys()->all())],
            'targets' => ['sometimes', 'array'],
            'targets.*' => ['nullable', 'integer', Rule::in($entries->keys()->all())],
        ]);

        $read = array_map('intval', $values['read']);
        $choices = TargetCalendar::choices($values, $entries);

        foreach ($choices as $id) {
            if ($id !== null && ! $entries[$id]->writable) {
                return back()->with('error', __('statamic-booking::cp.caldav_target_not_writable'));
            }
        }

        TargetCalendar::setChoices('caldav', $choices, function () use ($read): void {
            foreach (CalDavCalendarEntry::query()->get() as $entry) {
                $ticked = in_array($entry->id, $read, true);

                if ($ticked && ! $entry->read_busy) {
                    // Until it is read, nothing can be vouched for: it counts as never loaded.
                    $entry->fill(['busy' => null, 'fetched_at' => null, 'last_error' => null, 'ctag' => null, 'window_to' => null]);
                }

                $entry->fill(['read_busy' => $ticked])->save();
            }
        });

        Artisan::call('statamic:booking:caldav', ['--skip-calendar-list' => true]);

        return $this->answer(back(), 'statamic-booking::cp.caldav_saved');
    }

    /** Read the account's calendar list again (a calendar was added on the server). */
    public function refreshCalendars(int $account): RedirectResponse
    {
        $this->authorize('manage booking setup');
        $account = CalDavConnection::query()->findOrFail($account);

        if (app(CalDavSync::class)->refreshCalendars($account)) {
            Artisan::call('statamic:booking:caldav', ['--skip-calendar-list' => true]);
        }

        return $this->answer(back(), 'statamic-booking::cp.caldav_calendars_refreshed');
    }

    public function resync(): RedirectResponse
    {
        $this->authorize('manage booking setup');
        abort_if(CalDavConnection::accounts()->isEmpty(), 404);

        // The host asked for it: this includes the bookings from before an account was connected.
        if (CalendarCatchUp::supported(new CalDavConnection)) {
            CalDavConnection::query()->whereNotNull('catch_up_since')->update(['catch_up_since' => null]);
        }
        Artisan::call('statamic:booking:caldav');

        return $this->answer(back(), 'statamic-booking::cp.caldav_resynced');
    }

    public function disconnect(int $account): RedirectResponse
    {
        $this->authorize('manage booking setup');
        $account = CalDavConnection::query()->findOrFail($account);

        // CalDAV has no token to revoke: the app-specific password is removed on the provider's side
        // (iCloud: account.apple.com, Sign-In and Security, App-Specific Passwords). The events already
        // written stay in the calendar; the addon only forgets its login, its list and its assignments.
        DB::transaction(function () use ($account): void {
            CalDavEvent::query()->where('caldav_id', $account->id)->delete();
            CalDavCalendarEntry::query()->forAccount($account)->delete();
            $account->delete();
        });

        return redirect(cp_route('booking.caldav.index'))->with('success', __('statamic-booking::cp.caldav_disconnected'));
    }

    /** @return list<array{key: string, label: string, url: string}> */
    private function presets(): array
    {
        return [
            ['key' => 'icloud', 'label' => 'iCloud', 'url' => 'https://caldav.icloud.com/'],
            ['key' => 'fastmail', 'label' => 'Fastmail', 'url' => 'https://caldav.fastmail.com/'],
            ['key' => 'nextcloud', 'label' => 'Nextcloud', 'url' => 'https://cloud.example.com/remote.php/dav/'],
            ['key' => 'custom', 'label' => __('statamic-booking::cp.caldav_preset_custom'), 'url' => ''],
        ];
    }

    /** A green toast only when the server actually answered: otherwise the host sees what went wrong. */
    private function answer(RedirectResponse $response, string $success): RedirectResponse
    {
        $problem = null;

        foreach (CalDavConnection::accounts() as $account) {
            if (! $account->isConnected()) {
                $problem ??= $account->displayName().' '.__('statamic-booking::cp.caldav_status_reauth');
            }

            $problem ??= $account->last_error ?? $account->write_error;
        }

        foreach (CalDavCalendarEntry::reading() as $entry) {
            $problem ??= $entry->last_error;
        }

        return $problem === null
            ? $response->with('success', __($success))
            : $response->with('error', __('statamic-booking::cp.caldav_problem', ['error' => trim($problem)]));
    }
}
