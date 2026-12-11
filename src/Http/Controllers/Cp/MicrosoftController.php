<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Goldnead\StatamicBooking\Native\Calendars\CalendarCatchUp;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftClient;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftException;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftHealth;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftSync;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftWriter;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Statamic\Http\Controllers\CP\CpController;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Connect Microsoft accounts, choose their calendars and disconnect them again.
 *
 * Several accounts can be connected (a business and a private one). Each lists its calendars:
 * ticked ones close the slots they cover, exactly one receives the bookings as events.
 *
 * Everything here needs `manage booking setup`: the connection decides which
 * calendars the host's availability is read from and written to.
 */
class MicrosoftController extends CpController
{
    private const STATE = 'statamic-booking.microsoft.state';

    private const RETURN_TO = 'statamic-booking.microsoft.return';

    private function microsoft(): MicrosoftClient
    {
        return app(MicrosoftClient::class);
    }

    public function index()
    {
        $this->authorize('manage booking setup');

        $title = __('statamic-booking::cp.microsoft');
        if ($setup = Setup::guard($title, (new MicrosoftConnection)->getTable(), (new MicrosoftCalendarEntry)->getTable(), (new MicrosoftEvent)->getTable())) {
            return $setup;
        }

        $accounts = MicrosoftConnection::accounts()->load('calendars');
        $defaultHostId = Host::default()->id;

        return Inertia::render('statamic-booking::Microsoft/Index', [
            'title' => $title,
            'hosts' => Host::choices(),
            'currentTarget' => TargetCalendar::current(),
            'hostTargets' => TargetCalendar::perHost(),
            'configured' => $this->microsoft()->configured(),
            'redirectUri' => $this->microsoft()->redirectUri(),
            'accounts' => $accounts->map(fn (MicrosoftConnection $account) => [
                'id' => $account->id,
                'hostId' => $account->host_id ?? $defaultHostId,
                'email' => $account->email,
                'status' => $account->status,
                'lastError' => $account->last_error,
                'connectedAt' => $account->connected_at?->toIso8601String(),
                'canRead' => $account->canRead(),
                'canWrite' => $account->canWrite(),
                'writeError' => $account->write_error,
                'writeFailedAt' => $account->write_failed_at?->toIso8601String(),
                'urls' => [
                    'host' => cp_route('booking.accounts.host', ['provider' => 'microsoft', 'account' => $account->id]),
                    'refresh' => cp_route('booking.microsoft.calendars.refresh', $account->id),
                    'disconnect' => cp_route('booking.microsoft.disconnect', $account->id),
                ],
                'calendars' => $account->calendars->map(function (MicrosoftCalendarEntry $entry) use ($account) {
                    $entry->setRelation('account', $account);

                    return [
                        'id' => $entry->id,
                        'calendarId' => $entry->calendar_id,
                        'summary' => $entry->label(),
                        'primary' => $entry->is_primary,
                        'writable' => $entry->writable,
                        'readBusy' => $entry->read_busy,
                        'isTarget' => $entry->is_target,
                        'healthReason' => MicrosoftHealth::reason($entry),
                        'fetchedAt' => $entry->fetched_at?->toIso8601String(),
                        'lastError' => $entry->last_error,
                    ];
                })->values(),
            ])->values(),
            'eventCount' => $accounts->isEmpty() ? 0 : MicrosoftEvent::query()->count(),
            'waiting' => CalendarCatchUp::waiting(app(MicrosoftWriter::class), MicrosoftCalendarEntry::targets()),
            'urls' => [
                'connect' => cp_route('booking.microsoft.connect'),
                'update' => cp_route('booking.microsoft.update'),
                'resync' => cp_route('booking.microsoft.resync'),
            ],
        ]);
    }

    /** The ticks and the target calendar of all accounts, saved together. */
    public function update(Request $request): RedirectResponse
    {
        $this->authorize('manage booking setup');

        $entries = MicrosoftCalendarEntry::query()->with('account')->get()->keyBy('id');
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

        foreach ($read as $id) {
            if (! $entries[$id]->account->canRead()) {
                return back()->with('error', __('statamic-booking::cp.microsoft_scope_missing'));
            }
        }
        foreach ($choices as $id) {
            if ($id !== null && (! $entries[$id]->writable || ! $entries[$id]->account->canWrite())) {
                return back()->with('error', __('statamic-booking::cp.microsoft_target_not_writable'));
            }
        }

        TargetCalendar::setChoices('microsoft', $choices, function () use ($read): void {
            foreach (MicrosoftCalendarEntry::query()->get() as $entry) {
                $ticked = in_array($entry->id, $read, true);

                if ($ticked && ! $entry->read_busy) {
                    // Until it is read, nothing can be vouched for: it counts as never loaded.
                    $entry->fill(['busy' => null, 'fetched_at' => null, 'last_error' => null]);
                }

                $entry->fill(['read_busy' => $ticked])->save();
            }
        });

        Artisan::call('statamic:booking:microsoft', ['--skip-calendar-list' => true]);

        return $this->answer(back(), 'statamic-booking::cp.microsoft_saved');
    }

    public function connect(Request $request): SymfonyResponse
    {
        $this->authorize('manage booking setup');

        if (! $this->microsoft()->configured()) {
            return redirect(cp_route('booking.microsoft.index'))->with('error', __('statamic-booking::cp.microsoft_not_configured'));
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE, $state);
        $request->session()->forget(self::RETURN_TO);
        if ($request->query('return') === 'connected') {
            $request->session()->put(self::RETURN_TO, 'connected');
        }

        // Inertia::location: from the Inertia page this becomes a full page visit (a fetch could
        // not follow a redirect to another origin), from a plain request an ordinary redirect.
        return Inertia::location($this->microsoft()->authorizationUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->authorize('manage booking setup');

        $returnTo = $request->session()->pull(self::RETURN_TO);
        $index = redirect(cp_route($returnTo === 'connected' ? 'booking.connected.index' : 'booking.microsoft.index'));
        $expected = $request->session()->pull(self::STATE);

        // The state ties the answer to the click that started it (CSRF on the redirect back).
        $state = $request->query('state');
        if (! is_string($expected) || ! is_string($state) || ! hash_equals($expected, $state)) {
            return $index->with('error', __('statamic-booking::cp.microsoft_state_mismatch'));
        }

        if ($request->query('error') !== null || ! is_string($request->query('code')) || $request->query('code') === '') {
            return $index->with('error', __('statamic-booking::cp.microsoft_denied'));
        }

        if (! $this->microsoft()->configured()) {
            return $index->with('error', __('statamic-booking::cp.microsoft_not_configured'));
        }

        try {
            $tokens = $this->microsoft()->exchangeCode($request->query('code'));
            if ($tokens['refresh_token'] === null) {
                return $index->with('error', __('statamic-booking::cp.microsoft_no_refresh_token'));
            }
            $profile = $this->microsoft()->profile($tokens['access_token']);
        } catch (MicrosoftException $e) {
            report($e);

            return $index->with('error', __('statamic-booking::cp.microsoft_exchange_failed'));
        }

        $account = MicrosoftConnection::query()->updateOrCreate(['graph_user_id' => $profile['id']], $tokens + [
            'email' => $profile['email'],
            'status' => MicrosoftConnection::STATUS_CONNECTED,
            'connected_at' => CarbonImmutable::now(),
            'last_error' => null,
        ]);

        if ($account->wasRecentlyCreated && CalendarCatchUp::supported($account)) {
            // The bookings that exist now are not written into this calendar on their own (see `resync`).
            $account->forceFill(['catch_up_since' => CarbonImmutable::now()])->save();
        }

        Artisan::call('statamic:booking:microsoft');

        if (! $account->canRead()) {
            return $index->with('error', __('statamic-booking::cp.microsoft_scope_missing'));
        }

        return $this->answer($index, 'statamic-booking::cp.microsoft_connected');
    }

    /** Read the account's calendar list again (a calendar was added in Microsoft). */
    public function refreshCalendars(int $account): RedirectResponse
    {
        $this->authorize('manage booking setup');
        $account = MicrosoftConnection::query()->findOrFail($account);

        $sync = app(MicrosoftSync::class);
        if ($sync->refreshCalendars($account)) {
            Artisan::call('statamic:booking:microsoft', ['--skip-calendar-list' => true]);
        }

        return $this->answer(back(), 'statamic-booking::cp.microsoft_calendars_refreshed');
    }

    public function resync(): RedirectResponse
    {
        $this->authorize('manage booking setup');
        abort_if(MicrosoftConnection::accounts()->isEmpty(), 404);

        // The host asked for it: this includes the bookings from before an account was connected.
        if (CalendarCatchUp::supported(new MicrosoftConnection)) {
            MicrosoftConnection::query()->whereNotNull('catch_up_since')->update(['catch_up_since' => null]);
        }
        Artisan::call('statamic:booking:microsoft');

        return $this->answer(back(), 'statamic-booking::cp.microsoft_resynced');
    }

    public function disconnect(int $account): RedirectResponse
    {
        $this->authorize('manage booking setup');
        $account = MicrosoftConnection::query()->findOrFail($account);

        // Microsoft provides no per-app token revocation endpoint for both account types.
        // revokeSignInSessions is account-wide and unavailable for personal accounts.
        // https://learn.microsoft.com/graph/api/user-revokesigninsessions
        DB::transaction(function () use ($account): void {
            MicrosoftEvent::query()->where('microsoft_id', $account->id)->delete();
            MicrosoftCalendarEntry::query()->forAccount($account)->delete();
            $account->delete();
        });

        return redirect(cp_route('booking.microsoft.index'))->with('success', __('statamic-booking::cp.microsoft_disconnected'));
    }

    /** A green toast only when Microsoft actually answered: otherwise the host sees what went wrong. */
    private function answer(RedirectResponse $response, string $success): RedirectResponse
    {
        $problem = null;

        foreach (MicrosoftConnection::accounts() as $account) {
            if (! $account->isConnected()) {
                $problem ??= ($account->email ?? '').' '.__('statamic-booking::cp.microsoft_status_reauth');
            }

            $problem ??= $account->last_error ?? $account->write_error;
        }

        foreach (MicrosoftCalendarEntry::reading() as $entry) {
            $problem ??= $entry->last_error;
        }

        return $problem === null
            ? $response->with('success', __($success))
            : $response->with('error', __('statamic-booking::cp.microsoft_problem', ['error' => trim($problem)]));
    }
}
