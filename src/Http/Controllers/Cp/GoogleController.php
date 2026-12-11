<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\Calendars\CalendarCatchUp;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Native\Google\GoogleException;
use Goldnead\StatamicBooking\Native\Google\GoogleHealth;
use Goldnead\StatamicBooking\Native\Google\GoogleSync;
use Goldnead\StatamicBooking\Native\Google\GoogleWriter;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Statamic\Http\Controllers\CP\CpController;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Connect Google accounts, choose their calendars and disconnect them again.
 *
 * Several accounts can be connected (a business and a private one). Each lists its calendars:
 * ticked ones close the slots they cover, exactly one receives the bookings as events.
 *
 * Everything here needs `manage booking setup`: the connection decides which
 * calendars the host's availability is read from and written to.
 */
class GoogleController extends CpController
{
    private const STATE = 'statamic-booking.google.state';

    private const RETURN_TO = 'statamic-booking.google.return';

    private function google(): GoogleClient
    {
        return app(GoogleClient::class);
    }

    public function index()
    {
        $this->authorize('manage booking setup');

        $title = __('statamic-booking::cp.google');
        if ($setup = Setup::guard($title, (new GoogleConnection)->getTable(), (new GoogleCalendarEntry)->getTable(), (new GoogleEvent)->getTable())) {
            return $setup;
        }

        $accounts = GoogleConnection::accounts()->load('calendars');
        $target = GoogleCalendarEntry::target();
        $defaultHostId = Host::default()->id;

        return Inertia::render('statamic-booking::Google/Index', [
            'title' => $title,
            'hosts' => Host::choices(),
            'currentTarget' => TargetCalendar::current(),
            'hostTargets' => TargetCalendar::perHost(),
            'configured' => $this->google()->configured(),
            'redirectUri' => $this->google()->redirectUri(),
            'accounts' => $accounts->map(fn (GoogleConnection $account) => [
                'id' => $account->id,
                'hostId' => $account->host_id ?? $defaultHostId,
                'email' => $account->email,
                'status' => $account->status,
                'lastError' => $account->last_error,
                'connectedAt' => $account->connected_at?->toIso8601String(),
                'canRead' => $account->grants(GoogleClient::SCOPE_FREEBUSY),
                'canWrite' => $account->grants(GoogleClient::SCOPE_EVENTS),
                'urls' => [
                    'host' => cp_route('booking.accounts.host', ['provider' => 'google', 'account' => $account->id]),
                    'refresh' => cp_route('booking.google.calendars.refresh', $account->id),
                    'disconnect' => cp_route('booking.google.disconnect', $account->id),
                ],
                'calendars' => $account->calendars->map(function (GoogleCalendarEntry $entry) use ($account) {
                    $entry->setRelation('account', $account);

                    return [
                        'id' => $entry->id,
                        'calendarId' => $entry->calendar_id,
                        'summary' => $entry->label(),
                        'primary' => $entry->is_primary,
                        'writable' => $entry->writable,
                        'readBusy' => $entry->read_busy,
                        'isTarget' => $entry->is_target,
                        'healthReason' => GoogleHealth::reason($entry),
                        'fetchedAt' => $entry->fetched_at?->toIso8601String(),
                        'lastError' => $entry->last_error,
                    ];
                })->values(),
            ])->values(),
            'writeError' => $target?->account->write_error,
            'writeFailedAt' => $target?->account->write_failed_at?->toIso8601String(),
            'eventCount' => $accounts->isEmpty() ? 0 : GoogleEvent::query()->count(),
            'waiting' => CalendarCatchUp::waiting(app(GoogleWriter::class), GoogleCalendarEntry::targets()),
            'urls' => [
                'connect' => cp_route('booking.google.connect'),
                'update' => cp_route('booking.google.update'),
                'resync' => cp_route('booking.google.resync'),
            ],
        ]);
    }

    /** The ticks and the target calendar of all accounts, saved together. */
    public function update(Request $request): RedirectResponse
    {
        $this->authorize('manage booking setup');

        $entries = GoogleCalendarEntry::query()->with('account')->get()->keyBy('id');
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

        // Only what Google granted can be switched on (the consent screen lets the user untick single permissions).
        foreach ($read as $id) {
            if (! $entries[$id]->account->grants(GoogleClient::SCOPE_FREEBUSY)) {
                return back()->with('error', __('statamic-booking::cp.google_scope_missing'));
            }
        }
        foreach ($choices as $id) {
            if ($id !== null && (! $entries[$id]->writable || ! $entries[$id]->account->grants(GoogleClient::SCOPE_EVENTS))) {
                return back()->with('error', __('statamic-booking::cp.google_target_not_writable'));
            }
        }

        $newlyRead = [];
        TargetCalendar::setChoices('google', $choices, function () use ($read, &$newlyRead): void {
            foreach (GoogleCalendarEntry::query()->get() as $entry) {
                $ticked = in_array($entry->id, $read, true);

                if ($ticked && ! $entry->read_busy) {
                    // Until it is read, nothing can be vouched for: it counts as never loaded.
                    $entry->fill(['busy' => null, 'fetched_at' => null, 'last_error' => null]);
                    $newlyRead[$entry->google_id] = true;
                }

                $entry->fill(['read_busy' => $ticked])->save();
            }
        });

        foreach (array_keys($newlyRead) as $accountId) {
            if (($account = GoogleConnection::query()->find($accountId)) !== null) {
                app(GoogleSync::class)->refresh($account);
            }
        }

        // A new target: write what is missing.
        Artisan::call('statamic:booking:google');

        return $this->answer(back(), 'statamic-booking::cp.google_saved');
    }

    public function connect(Request $request): SymfonyResponse
    {
        $this->authorize('manage booking setup');

        if (! $this->google()->configured()) {
            return redirect(cp_route('booking.google.index'))->with('error', __('statamic-booking::cp.google_not_configured'));
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE, $state);
        $request->session()->forget(self::RETURN_TO);
        if ($request->query('return') === 'connected') {
            $request->session()->put(self::RETURN_TO, 'connected');
        }

        // Inertia::location: from the Inertia page this becomes a full page visit (a fetch could
        // not follow a redirect to another origin), from a plain request an ordinary redirect.
        return Inertia::location($this->google()->authorizationUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->authorize('manage booking setup');

        $returnTo = $request->session()->pull(self::RETURN_TO);
        $index = redirect(cp_route($returnTo === 'connected' ? 'booking.connected.index' : 'booking.google.index'));
        $expected = $request->session()->pull(self::STATE);

        // The state ties the answer to the click that started it (CSRF on the redirect back).
        if (! is_string($expected) || ! hash_equals($expected, (string) $request->query('state'))) {
            return $index->with('error', __('statamic-booking::cp.google_state_mismatch'));
        }

        if ($request->query('error') !== null || ! is_string($request->query('code')) || $request->query('code') === '') {
            return $index->with('error', __('statamic-booking::cp.google_denied'));
        }

        try {
            $tokens = $this->google()->exchangeCode($request->query('code'));
        } catch (GoogleException $e) {
            report($e);

            return $index->with('error', __('statamic-booking::cp.google_exchange_failed'));
        }

        if (! is_string($tokens['refresh_token']) || $tokens['refresh_token'] === '') {
            // Without it the link would die within the hour: refuse instead of pretending.
            return $index->with('error', __('statamic-booking::cp.google_no_refresh_token'));
        }

        $account = new GoogleConnection;
        $account->forceFill([
            'access_token' => $tokens['access_token'],
            'access_expires_at' => CarbonImmutable::now()->addSeconds($tokens['expires_in']),
            'refresh_token' => $tokens['refresh_token'],
            'scope' => $tokens['scope'],
            'status' => GoogleConnection::STATUS_CONNECTED,
            'connected_at' => CarbonImmutable::now(),
            // The bookings that exist now are not written into this calendar on their own (see `resync`).
        ] + (CalendarCatchUp::supported($account) ? ['catch_up_since' => CarbonImmutable::now()] : []))->save();

        $sync = app(GoogleSync::class);
        $listed = $sync->refreshCalendars($account);

        // The same Google account connected a second time (a new consent after it expired) is the same account.
        $same = $account->email === null ? null : GoogleConnection::query()->where('email', $account->email)->where('id', '!=', $account->id)->first();
        if ($same !== null) {
            $same->forceFill($account->only(['access_token', 'access_expires_at', 'refresh_token', 'scope', 'status', 'connected_at']) + ['last_error' => null])->save();
            GoogleCalendarEntry::query()->forAccount($account)->delete();
            $account->delete();
            $account = $same;
            $listed = $sync->refreshCalendars($account);
        }

        if ($listed) {
            $sync->refresh($account);
        }
        Artisan::call('statamic:booking:google');

        $all = $account->grants(GoogleClient::SCOPE_FREEBUSY) && $account->grants(GoogleClient::SCOPE_EVENTS) && $account->grants(GoogleClient::SCOPE_CALENDAR_LIST);
        if (! $all) {
            return $index->with('info', __('statamic-booking::cp.google_partial'));
        }

        return $this->answer($index, 'statamic-booking::cp.google_connected');
    }

    /** Read the account's calendar list again (a calendar was added in Google). */
    public function refreshCalendars(int $account): RedirectResponse
    {
        $this->authorize('manage booking setup');
        $account = GoogleConnection::query()->findOrFail($account);

        app(GoogleSync::class)->refreshCalendars($account);

        return $this->answer(back(), 'statamic-booking::cp.google_calendars_refreshed');
    }

    public function resync(): RedirectResponse
    {
        $this->authorize('manage booking setup');
        abort_if(GoogleConnection::accounts()->isEmpty(), 404);

        // The host asked for it: this includes the bookings from before an account was connected.
        if (CalendarCatchUp::supported(new GoogleConnection)) {
            GoogleConnection::query()->whereNotNull('catch_up_since')->update(['catch_up_since' => null]);
        }
        Artisan::call('statamic:booking:google');

        return $this->answer(back(), 'statamic-booking::cp.google_resynced');
    }

    public function disconnect(int $account): RedirectResponse
    {
        $this->authorize('manage booking setup');
        $account = GoogleConnection::query()->findOrFail($account);

        // Best effort: whatever Google answers, the stored tokens go. Events already written stay in Google.
        $revoked = $this->google()->revoke($account);
        GoogleEvent::query()->where('google_id', $account->id)->delete();
        GoogleCalendarEntry::query()->forAccount($account)->delete();
        $account->delete();

        if (! $revoked) {
            return redirect(cp_route('booking.google.index'))->with('info', __('statamic-booking::cp.google_disconnected_revoke_failed'));
        }

        return redirect(cp_route('booking.google.index'))->with('success', __('statamic-booking::cp.google_disconnected'));
    }

    /** A green toast only when Google actually answered: otherwise the host sees what went wrong. */
    private function answer(RedirectResponse $response, string $success): RedirectResponse
    {
        $problem = null;

        foreach (GoogleConnection::accounts() as $account) {
            if (! $account->isConnected()) {
                $problem ??= ($account->email ?? '').' '.__('statamic-booking::cp.google_status_reauth');
            }

            $problem ??= $account->last_error;
        }

        foreach (GoogleCalendarEntry::reading() as $entry) {
            $problem ??= $entry->last_error;
        }

        $problem ??= GoogleCalendarEntry::target()?->account->write_error;

        return $problem === null
            ? $response->with('success', __($success))
            : $response->with('error', __('statamic-booking::cp.google_problem', ['error' => trim($problem)]));
    }
}
