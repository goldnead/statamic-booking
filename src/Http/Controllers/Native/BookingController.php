<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Native;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Integrations\Coaching\CoachingBridge;
use Goldnead\StatamicBooking\Integrations\Payments\PaymentsBridge;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\CancelNotAllowedException;
use Goldnead\StatamicBooking\Native\CheckoutFailedException;
use Goldnead\StatamicBooking\Native\CheckoutRefusedException;
use Goldnead\StatamicBooking\Native\CoachingCreditCheckFailedException;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Goldnead\StatamicBooking\Native\NoCoachingCreditException;
use Goldnead\StatamicBooking\Native\SingleLinkUnavailableException;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Native\TooManyOpenBookingsException;
use Goldnead\StatamicBooking\Support\BookingRedirect;
use Goldnead\StatamicBooking\Support\Language;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Statamic\Facades\Entry;

class BookingController
{
    public function __construct(private readonly BookingService $bookings, private readonly SlotFinder $slots) {}

    public function slots(Request $request, string $type): JsonResponse|Response
    {
        // Die zwei überlappenden Pfade bedienen weiterhin die JSON-API
        // einer Terminart namens "embed" und die iframe-Ansicht für "slots"/"days".
        if ($type === 'embed' && ! $request->expectsJson() && ! $request->hasAny(['from', 'to'])) {
            return app(BookingPageController::class)->embed($request, 'slots')->header('Vary', 'Accept');
        }
        $request->headers->set('Accept', 'application/json');
        $event = $this->activeType($type)->forDuration($request->query('duration'));
        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $timezone = $event->hostTimezone();
        $from = CarbonImmutable::parse($dates['from'], $timezone);
        $to = CarbonImmutable::parse($dates['to'], $timezone);

        if ($to > $from->addDays(42)) {
            throw ValidationException::withMessages(['to' => __('statamic-booking::native.date_range')]);
        }

        $slots = array_map(
            // A group appointment also says how many seats are left.
            fn (array $slot) => ['start' => $slot['start']->toIso8601ZuluString()]
                + (isset($slot['seats_left']) ? ['seats_left' => $slot['seats_left'], 'capacity' => $slot['capacity']] : []),
            $this->slots->slots($event, $from, $to),
        );

        return response()->json([
            'timezone' => $timezone,
            'duration' => $event->duration_minutes,
            'slots' => $slots,
            // Closed because a calendar feed does not load, not because nothing is free.
            'unavailable' => $slots === [] && FeedHealth::blockingFor($event),
        ])->header('Vary', 'Accept');
    }

    public function days(Request $request, string $type): JsonResponse|Response
    {
        if ($type === 'embed' && ! $request->expectsJson() && ! $request->has('month')) {
            return app(BookingPageController::class)->embed($request, 'days')->header('Vary', 'Accept');
        }
        $request->headers->set('Accept', 'application/json');
        $event = $this->activeType($type)->forDuration($request->query('duration'));
        $month = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];
        $timezone = $event->hostTimezone();
        $first = CarbonImmutable::parse($month.'-01', $timezone);
        $days = [];

        foreach ($this->slots->slots($event, $first, $first->endOfMonth()) as $slot) {
            $date = $slot['start']->setTimezone($timezone)->toDateString();
            $days[$date] = ($days[$date] ?? 0) + 1;
        }

        return response()->json([
            'timezone' => $timezone,
            'month' => $month,
            'days' => (object) $days,
            'unavailable' => $days === [] && FeedHealth::blockingFor($event),
        ])->header('Vary', 'Accept');
    }

    public function book(Request $request, string $type): JsonResponse|RedirectResponse|Response
    {
        $event = $this->activeType($type);
        $once = $request->input('once');
        if ($request->has('once') && (! is_string($once) || ! preg_match('/\A[A-Za-z0-9]{40}\z/', $once))) {
            return $this->gone($request, new SingleLinkUnavailableException);
        }

        try {
            return $this->submit($request, $event, $once);
        } catch (ValidationException $e) {
            if (! $request->expectsJson()) {
                // Without JavaScript the guest lands back at the form, not at the top of the page.
                $target = $once !== null ? $this->onceUrl($request, $once) : (string) strtok(url()->previous(), '#');
                $fragment = $this->anchor($request);
                $e->redirectTo($fragment === null ? $target : $target.'#'.$fragment);
            }

            throw $e;
        }
    }

    private function submit(Request $request, EventType $event, ?string $once): JsonResponse|RedirectResponse|Response
    {
        $back = fn () => $this->withAnchor($request, $once === null ? back() : redirect()->to($this->onceUrl($request, $once)));

        if ($request->filled('website')) {
            return $request->expectsJson()
                ? response()->json(['status' => $event->requires_confirmation ? Booking::STATUS_REQUESTED : Booking::STATUS_BOOKED, 'manage_url' => null])
                : $back();
        }

        $duration = $request->input('duration');
        if ($event->forDuration($duration)->price_cents !== null && ! PaymentsBridge::available()) {
            throw ValidationException::withMessages(['start' => __('statamic-booking::native.paid')]);
        }

        try {
            $result = $this->bookings->book(
                $event,
                $this->start($request),
                $request->only(['name', 'email', 'timezone', 'answers', 'language']),
                duration: $duration,
                once: $once,
            );
        } catch (SingleLinkUnavailableException $e) {
            return $this->gone($request, $e);
        } catch (SlotTakenException) {
            $key = FeedHealth::blockingFor($event) ? 'picker_unavailable' : 'slot_taken';
            if ($once !== null && ! $request->expectsJson()) {
                return $back()->withErrors(['start' => __('statamic-booking::native.'.$key)])->withInput();
            }

            return $this->conflict($request, $key);
        } catch (TooManyOpenBookingsException) {
            throw ValidationException::withMessages(['email' => __('statamic-booking::native.booking_limit')]);
        } catch (NoCoachingCreditException) {
            throw ValidationException::withMessages(['email' => __('statamic-booking::native.no_coaching_credit')]);
        } catch (CoachingCreditCheckFailedException) {
            $message = __('statamic-booking::native.booking_unavailable');

            return $request->expectsJson()
                ? response()->json(['message' => $message], 503)
                : $back()->withInput()->withErrors(['start' => $message]);
        } catch (CheckoutRefusedException $e) {
            throw ValidationException::withMessages(['start' => $e->getMessage()]);
        } catch (CheckoutFailedException $e) {
            report($e);
            $message = __('statamic-booking::native.checkout_failed');

            return $request->expectsJson()
                ? response()->json(['message' => $message], 502)
                : $back()->withInput()->withErrors(['start' => $message]);
        }

        if ($result['checkout_url'] !== null) {
            return $request->expectsJson()
                ? response()->json(['status' => Booking::STATUS_HELD, 'checkout_url' => $result['checkout_url']])
                : redirect()->away($result['checkout_url']);
        }

        // A coaching booking reserves a unit of whoever owns the typed email address. The
        // link only goes to that address by mail, never back to the browser that booked.
        if (CoachingBridge::enabled($event)) {
            return $request->expectsJson()
                ? response()->json(['status' => $result['booking']->status, 'manage_url' => null, 'check_email' => true])->header('Cache-Control', 'no-store')
                : ($once === null
                    ? $back()->with('statamic-booking.check_email', $event->handle)
                    : redirect()->route('statamic-booking.native.booked', ['lang' => Language::forBooking($result['booking'])]));
        }

        $booking = $result['booking'];
        if ($url = $this->successRedirect($booking)) {
            return $request->expectsJson()
                ? response()->json(['status' => $booking->status, 'redirect_url' => $url])->header('Cache-Control', 'no-store')
                : redirect()->away($url, headers: ['Referrer-Policy' => 'no-referrer']);
        }

        return $this->bookingResponse($request, $booking, $result['token']);
    }

    private function gone(Request $request, SingleLinkUnavailableException $e): JsonResponse|Response
    {
        return $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], 410)->header('Cache-Control', 'no-store')
            : BookingPageController::gone($e->getMessage());
    }

    private function onceUrl(Request $request, string $token): string
    {
        $month = $request->input('_booking_month');
        $date = is_string($month) && preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/', $month) ? ['booking_month' => $month] : [];

        return route('statamic-booking.native.once', ['token' => $token] + $date);
    }

    public function booked(): Response
    {
        return response()->view('statamic-booking::native.booked')
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function manage(Request $request, string $token): Response|RedirectResponse
    {
        return $this->managePage($request, $token, confirmingCancellation: false);
    }

    public function confirmCancellation(Request $request, string $token): Response|RedirectResponse
    {
        return $this->managePage($request, $token, confirmingCancellation: true);
    }

    public function confirmProposal(string $token, int $choice): Response
    {
        $booking = $this->byToken($token);

        return $this->proposalPage($booking, $token, $choice, $this->bookings->proposalStart($booking, $choice));
    }

    public function acceptProposal(Request $request, string $token, int $choice): Response|JsonResponse|RedirectResponse
    {
        $booking = $this->byToken($token);

        try {
            $newToken = $this->bookings->acceptProposal($booking, $token, $choice);
        } catch (SlotTakenException|ValidationException) {
            return $this->proposalPage($booking, $token, $choice, null);
        }

        return $this->bookingResponse($request, $booking->refresh(), $newToken)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function confirmDeclineProposals(string $token): Response
    {
        $booking = $this->byToken($token);
        $canDecline = $this->bookings->canDeclineProposals($booking);

        return $this->declineProposalsPage($booking, $token, canDecline: $canDecline, status: $canDecline ? 200 : 409);
    }

    public function declineProposals(string $token): Response
    {
        $booking = $this->byToken($token);

        try {
            $this->bookings->declineProposals($booking, $token);
        } catch (CancelNotAllowedException) {
            return $this->declineProposalsPage($booking, $token, status: 409);
        }

        return $this->declineProposalsPage($booking, $token, declined: true);
    }

    private function declineProposalsPage(Booking $booking, string $token, bool $canDecline = false, bool $declined = false, int $status = 200): Response
    {
        $language = Language::forBooking($booking);
        $css = PickerAssetController::url('picker.css');
        $bookingUrl = $this->proposalPickerUrl($booking, $language);

        return response()->view('statamic-booking::native.decline-proposals', compact(
            'token', 'canDecline', 'declined', 'language', 'css', 'bookingUrl',
        ), $status)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function proposalPage(Booking $booking, string $token, int $choice, ?CarbonImmutable $start): Response
    {
        $type = $booking->snapshot();
        $language = Language::forBooking($booking);
        $timezone = $booking->timezone ?? Host::siteTimezone();
        $css = PickerAssetController::url('picker.css');
        $bookingUrl = $this->proposalPickerUrl($booking, $language);
        $canDecline = $this->bookings->canDeclineProposals($booking);

        return response()->view('statamic-booking::native.proposal', compact(
            'token', 'choice', 'start', 'type', 'language', 'timezone', 'css', 'bookingUrl', 'canDecline',
        ), $start === null ? 409 : 200)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function proposalPickerUrl(Booking $booking, string $language): string
    {
        $liveType = $booking->eventType;

        return $liveType?->active
            ? route('statamic-booking.native.embed', ['type' => $liveType->handle, 'lang' => $language])
            : url('/');
    }

    private function managePage(Request $request, string $token, bool $confirmingCancellation): Response|RedirectResponse
    {
        $booking = $this->byToken($token);
        $liveType = $booking->eventType;
        $type = $booking->snapshot($liveType);
        $timezone = $booking->timezone ?? Host::siteTimezone();
        $canManage = $type !== null && $this->bookings->canManage($booking);
        $canCancel = $this->bookings->canCancel($booking);
        if ($confirmingCancellation && ! $canCancel) {
            return redirect()->route('statamic-booking.native.manage', ['token' => $token])
                ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        }

        $cancellationHours = $canCancel ? null : $this->bookings->managementCutoffHours($booking, forCancellation: true);
        $contactEmail = trim((string) config('statamic-booking.native.contact_email'))
            ?: trim((string) config('statamic-booking.native.host_email'));
        $css = PickerAssetController::url('picker.css');
        $coachingNoticeHours = $type === null ? null : CoachingBridge::noticeHours($type, $booking);
        $coachingMoveClosed = $canCancel && $this->bookings->missesCoachingMoveDeadline($booking);
        $coachingCreditForfeited = $this->coachingCreditForfeited($booking);
        $canReschedule = $canManage && $liveType?->active && ! $this->bookings->isPaid($booking);
        $showSlots = ! $confirmingCancellation && $canReschedule && $request->boolean('reschedule');
        $slots = [];

        if ($showSlots) {
            $today = CarbonImmutable::now($type->hostTimezone())->startOfDay();
            $slots = array_filter(
                $this->slots->slots($type, $today, $today->addDays(13), ignore: $booking),
                fn (array $slot) => ! $slot['start']->equalTo($booking->scheduled_at),
            );
        }

        return response()->view('statamic-booking::native.manage', compact(
            'booking', 'type', 'timezone', 'token', 'canManage', 'canCancel', 'coachingNoticeHours', 'coachingMoveClosed', 'coachingCreditForfeited', 'showSlots', 'slots',
            'confirmingCancellation', 'cancellationHours', 'contactEmail', 'css', 'canReschedule',
        ))->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function cancel(Request $request, string $token): JsonResponse|RedirectResponse
    {
        $booking = $this->byToken($token);

        try {
            $reason = $request->input('reason');
            $this->bookings->cancel($booking, null, is_string($reason) ? $reason : null);
        } catch (CancelNotAllowedException) {
            return $this->conflict($request, 'closed', $token);
        }

        return $this->bookingResponse($request, $booking->refresh(), $token);
    }

    public function reschedule(Request $request, string $token): JsonResponse|RedirectResponse
    {
        $booking = $this->byToken($token);
        if ($this->bookings->isPaid($booking)) {
            throw ValidationException::withMessages(['start' => __('statamic-booking::native.paid')]);
        }

        try {
            $result = $this->bookings->reschedule($booking, $this->start($request));
        } catch (SlotTakenException) {
            return $this->conflict($request, $booking->eventType !== null && FeedHealth::blockingFor($booking->eventType) ? 'picker_unavailable' : 'slot_taken', $token);
        } catch (CancelNotAllowedException) {
            $booking->refresh();
            $key = 'closed';
            if ($this->bookings->canCancel($booking) && $this->bookings->missesCoachingMoveDeadline($booking)) {
                $key = $this->coachingCreditForfeited($booking) ? 'coaching_move_closed_forfeit' : 'coaching_move_closed';
            }

            return $this->conflict($request, $key, $token);
        }

        return $this->bookingResponse($request, $result['booking'], $result['token']);
    }

    private function coachingCreditForfeited(Booking $booking): bool
    {
        $type = $booking->eventType;
        $hours = $type === null ? null : CoachingBridge::noticeHours($type, $booking);

        return $hours !== null
            && ($booking->meta['coaching']['has_reserved_credit'] ?? false)
            && $booking->scheduled_at?->subHours($hours) < CarbonImmutable::now();
    }

    private function activeType(string $handle): EventType
    {
        return EventType::query()->where('handle', $handle)->where('active', true)->firstOrFail();
    }

    private function byToken(string $token): Booking
    {
        return $this->bookings->findByToken($token) ?? abort(404);
    }

    private function start(Request $request): CarbonImmutable
    {
        $value = $request->validate([
            'start' => ['bail', 'required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|\+00:00)$/D', 'date'],
        ], ['start.required' => __('statamic-booking::native.validation_start')])['start'];

        return CarbonImmutable::parse($value)->utc();
    }

    private function bookingResponse(Request $request, Booking $booking, string $token): JsonResponse|RedirectResponse
    {
        $url = route('statamic-booking.native.manage', ['token' => $token]);

        return $request->expectsJson()
            ? response()->json(['status' => $booking->status, 'manage_url' => $url])->header('Cache-Control', 'no-store')
            : redirect()->to($url);
    }

    private function successRedirect(Booking $booking): ?string
    {
        $type = $booking->snapshot();
        $url = $type?->redirect_url;
        // A page of the site is stored as `entry::<id>` (the `link` fieldtype): its address is whatever it is today.
        if (is_string($url) && str_starts_with($url, 'entry::')) {
            $page = Entry::find(substr($url, strlen('entry::')));
            $url = $page instanceof \Statamic\Entries\Entry && $page->published() ? $page->absoluteUrl() : null;
        }
        if ($type === null || $url === null) {
            return null;
        }
        if (! BookingRedirect::isRelativePath($url)
            && (filter_var($url, FILTER_VALIDATE_URL) === false
                || ! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true))) {
            return null;
        }

        [$url, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$base, $query] = array_pad(explode('?', $url, 2), 2, '');
        // Vorhandene Parameter behalten, reservierte Schlüssel durch Buchungsdaten ersetzen.
        $parameters = [
            'booking_status' => $booking->status,
            'event_type' => $type->handle,
            'start' => $booking->scheduled_at?->utc()->toIso8601ZuluString(),
        ];
        $pairs = array_filter(explode('&', $query), fn (string $pair) => $pair !== ''
            && ! array_key_exists(urldecode(explode('=', $pair, 2)[0]), $parameters));

        return $base.'?'.implode('&', [...$pairs, http_build_query($parameters, '', '&', PHP_QUERY_RFC3986)])
            .($fragment === null ? '' : '#'.$fragment);
    }

    private function conflict(Request $request, string $key, ?string $token = null): JsonResponse|RedirectResponse
    {
        $message = __('statamic-booking::native.'.$key);
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 409);
        }

        $redirect = $token === null ? back() : redirect()->route('statamic-booking.native.manage', ['token' => $token]);

        return $this->withAnchor($request, $redirect->withErrors(['start' => $message])->withInput());
    }

    /**
     * The calendar or picker the guest was using (hidden field of the form), as the fragment of the
     * redirect: every failed submit without JavaScript lands at the form with its messages instead
     * of at the top of the page. Only ids this package renders are taken over.
     */
    private function anchor(Request $request): ?string
    {
        foreach (['_booking_calendar', '_booking_picker'] as $field) {
            $anchor = $request->input($field);
            if (is_string($anchor) && preg_match('/^booking-(calendar|picker)-[a-z0-9_-]+-\d+\z/i', $anchor) === 1) {
                return $anchor;
            }
        }

        return null;
    }

    private function withAnchor(Request $request, RedirectResponse $redirect): RedirectResponse
    {
        $anchor = $this->anchor($request);

        return $anchor === null ? $redirect : $redirect->withFragment($anchor);
    }
}
