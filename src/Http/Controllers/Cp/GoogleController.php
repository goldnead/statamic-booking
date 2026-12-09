<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Native\Google\GoogleException;
use Goldnead\StatamicBooking\Native\Google\GoogleHealth;
use Goldnead\StatamicBooking\Native\Google\GoogleSync;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Statamic\Http\Controllers\CP\CpController;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Connect, set up and disconnect the host's Google calendar.
 *
 * Everything here needs `manage booking setup`: the connection decides which
 * calendar the host's availability is read from and written to.
 */
class GoogleController extends CpController
{
    private const STATE = 'statamic-booking.google.state';

    private function google(): GoogleClient
    {
        return app(GoogleClient::class);
    }

    public function index()
    {
        $this->authorize('manage booking setup');

        $title = __('statamic-booking::cp.google');
        if ($setup = Setup::guard($title, (new GoogleConnection)->getTable(), (new GoogleEvent)->getTable())) {
            return $setup;
        }

        $connection = GoogleConnection::current();

        return Inertia::render('statamic-booking::Google/Index', [
            'title' => $title,
            'configured' => $this->google()->configured(),
            'redirectUri' => $this->google()->redirectUri(),
            'connected' => $connection !== null,
            'status' => $connection?->status,
            'healthReason' => GoogleHealth::reason($connection),
            'calendarId' => $connection->calendar_id ?? 'primary',
            'readBusy' => $connection->read_busy ?? true,
            'writeEvents' => $connection->write_events ?? true,
            'canRead' => $connection === null || $this->granted($connection)['read'],
            'canWrite' => $connection === null || $this->granted($connection)['write'],
            'fetchedAt' => $connection?->fetched_at?->toIso8601String(),
            'lastError' => $connection?->last_error,
            'writeError' => $connection?->write_error,
            'writeFailedAt' => $connection?->write_failed_at?->toIso8601String(),
            'connectedAt' => $connection?->connected_at?->toIso8601String(),
            'eventCount' => $connection === null ? 0 : GoogleEvent::query()->count(),
            'urls' => [
                'connect' => cp_route('booking.google.connect'),
                'update' => cp_route('booking.google.update'),
                'resync' => cp_route('booking.google.resync'),
                'disconnect' => cp_route('booking.google.disconnect'),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorize('manage booking setup');

        $connection = GoogleConnection::current();
        abort_if($connection === null, 404);

        $values = $request->validate([
            'calendar_id' => ['required', 'string', 'max:255'],
            'read_busy' => ['required', 'boolean'],
            'write_events' => ['required', 'boolean'],
        ]);

        $granted = $this->granted($connection);
        if (($values['read_busy'] && ! $granted['read']) || ($values['write_events'] && ! $granted['write'])) {
            return back()->with('error', __('statamic-booking::cp.google_scope_missing'));
        }

        $changedCalendar = $values['calendar_id'] !== $connection->calendar_id;
        $connection->fill([
            'calendar_id' => trim($values['calendar_id']),
            'read_busy' => (bool) $values['read_busy'],
            'write_events' => (bool) $values['write_events'],
        ]);

        if ($changedCalendar || ($connection->isDirty('read_busy') && $connection->read_busy)) {
            // The copy belongs to the old calendar: until it is read again, nothing can be vouched for.
            $connection->fill(['busy' => null, 'fetched_at' => null, 'last_error' => null]);
        }

        $connection->save();

        if ($connection->read_busy && $connection->status === GoogleConnection::STATUS_CONNECTED) {
            app(GoogleSync::class)->refresh($connection);
        }

        // New calendar or newly switched on: write what is missing.
        Artisan::call('statamic:booking:google');

        return $this->answer(back(), $connection, 'statamic-booking::cp.google_saved');
    }

    public function connect(Request $request): SymfonyResponse
    {
        $this->authorize('manage booking setup');

        if (! $this->google()->configured()) {
            return redirect(cp_route('booking.google.index'))->with('error', __('statamic-booking::cp.google_not_configured'));
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE, $state);

        // Inertia::location: from the Inertia page this becomes a full page visit (a fetch could
        // not follow a redirect to another origin), from a plain request an ordinary redirect.
        return Inertia::location($this->google()->authorizationUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->authorize('manage booking setup');

        $index = redirect(cp_route('booking.google.index'));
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

        $existing = GoogleConnection::current();
        $refreshToken = $tokens['refresh_token'] ?: $existing?->refresh_token;
        if (! is_string($refreshToken) || $refreshToken === '') {
            // Without it the link would die within the hour: refuse instead of pretending.
            return $index->with('error', __('statamic-booking::cp.google_no_refresh_token'));
        }

        // The consent screen lets the user untick single permissions: only use what was granted.
        $granted = preg_split('/\s+/', trim($tokens['scope'])) ?: [];
        $canRead = in_array(GoogleClient::SCOPE_FREEBUSY, $granted, true);
        $canWrite = in_array(GoogleClient::SCOPE_EVENTS, $granted, true);

        $connection = $existing ?? new GoogleConnection;
        $connection->forceFill([
            'access_token' => $tokens['access_token'],
            'access_expires_at' => CarbonImmutable::now()->addSeconds($tokens['expires_in']),
            'refresh_token' => $refreshToken,
            'scope' => $tokens['scope'],
            'status' => GoogleConnection::STATUS_CONNECTED,
            'read_busy' => $canRead && ($existing->read_busy ?? true),
            'write_events' => $canWrite && ($existing->write_events ?? true),
            'busy' => null,
            'fetched_at' => null,
            'attempted_at' => null,
            'last_error' => null,
            'write_error' => null,
            'write_failed_at' => null,
            'connected_at' => CarbonImmutable::now(),
        ])->save();

        if ($connection->read_busy) {
            app(GoogleSync::class)->refresh($connection);
        }
        Artisan::call('statamic:booking:google');

        if (! $canRead || ! $canWrite) {
            return $index->with('info', __('statamic-booking::cp.google_partial'));
        }

        return $this->answer($index, $connection, 'statamic-booking::cp.google_connected');
    }

    public function resync(): RedirectResponse
    {
        $this->authorize('manage booking setup');
        abort_if(GoogleConnection::current() === null, 404);

        Artisan::call('statamic:booking:google');

        return $this->answer(back(), GoogleConnection::current(), 'statamic-booking::cp.google_resynced');
    }

    public function disconnect(): RedirectResponse
    {
        $this->authorize('manage booking setup');

        $connection = GoogleConnection::current();
        if ($connection !== null) {
            // Best effort: whatever Google answers, the stored tokens go. Events already written stay in Google.
            $revoked = $this->google()->revoke($connection);
            GoogleEvent::query()->delete();
            $connection->delete();

            if (! $revoked) {
                return redirect(cp_route('booking.google.index'))->with('info', __('statamic-booking::cp.google_disconnected_revoke_failed'));
            }
        }

        return redirect(cp_route('booking.google.index'))->with('success', __('statamic-booking::cp.google_disconnected'));
    }

    /** Which of the two permissions Google granted at the last consent. @return array{read: bool, write: bool} */
    private function granted(?GoogleConnection $connection): array
    {
        $scopes = preg_split('/\s+/', trim((string) $connection?->scope)) ?: [];

        return [
            'read' => in_array(GoogleClient::SCOPE_FREEBUSY, $scopes, true),
            'write' => in_array(GoogleClient::SCOPE_EVENTS, $scopes, true),
        ];
    }

    /** A green toast only when Google actually answered: otherwise the host sees what went wrong. */
    private function answer(RedirectResponse $response, ?GoogleConnection $connection, string $success): RedirectResponse
    {
        if ($connection === null) {
            return $response->with('success', __($success));
        }

        $connection->refresh();
        $problem = $connection->last_error ?? $connection->write_error;

        if ($connection->status !== GoogleConnection::STATUS_CONNECTED || $problem !== null) {
            return $response->with('error', __('statamic-booking::cp.google_problem', ['error' => $problem ?? __('statamic-booking::cp.google_status_reauth')]));
        }

        return $response->with('success', __($success));
    }
}
