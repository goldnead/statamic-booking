<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Native;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Integrations\Coaching\CoachingBridge;
use Goldnead\StatamicBooking\Integrations\Payments\PaymentsBridge;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\CancelNotAllowedException;
use Goldnead\StatamicBooking\Native\CheckoutFailedException;
use Goldnead\StatamicBooking\Native\CheckoutRefusedException;
use Goldnead\StatamicBooking\Native\CoachingCreditCheckFailedException;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Goldnead\StatamicBooking\Native\NoCoachingCreditException;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Native\TooManyOpenBookingsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class BookingController
{
    public function __construct(private readonly BookingService $bookings, private readonly SlotFinder $slots) {}

    public function slots(Request $request, string $type): JsonResponse
    {
        $request->headers->set('Accept', 'application/json');
        $event = $this->activeType($type)->forDuration($request->query('duration'));
        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $timezone = Schedule::current()->timezone;
        $from = CarbonImmutable::parse($dates['from'], $timezone);
        $to = CarbonImmutable::parse($dates['to'], $timezone);

        if ($to > $from->addDays(42)) {
            throw ValidationException::withMessages(['to' => __('statamic-booking::native.date_range')]);
        }

        $slots = array_map(
            fn (array $slot) => ['start' => $slot['start']->toIso8601ZuluString()],
            $this->slots->slots($event, $from, $to),
        );

        return response()->json([
            'timezone' => $timezone,
            'duration' => $event->duration_minutes,
            'slots' => $slots,
            // Closed because a calendar feed does not load, not because nothing is free.
            'unavailable' => $slots === [] && FeedHealth::anyBlocking(),
        ]);
    }

    public function days(Request $request, string $type): JsonResponse
    {
        $request->headers->set('Accept', 'application/json');
        $event = $this->activeType($type)->forDuration($request->query('duration'));
        $month = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];
        $timezone = Schedule::current()->timezone;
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
            'unavailable' => $days === [] && FeedHealth::anyBlocking(),
        ]);
    }

    public function book(Request $request, string $type): JsonResponse|RedirectResponse
    {
        $event = $this->activeType($type);

        if ($request->filled('website')) {
            return $request->expectsJson()
                ? response()->json(['status' => $event->requires_confirmation ? Booking::STATUS_REQUESTED : Booking::STATUS_BOOKED, 'manage_url' => null])
                : back();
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
            );
        } catch (SlotTakenException) {
            return $this->conflict($request, FeedHealth::anyBlocking() ? 'picker_unavailable' : 'slot_taken');
        } catch (TooManyOpenBookingsException) {
            throw ValidationException::withMessages(['email' => __('statamic-booking::native.booking_limit')]);
        } catch (NoCoachingCreditException) {
            throw ValidationException::withMessages(['email' => __('statamic-booking::native.no_coaching_credit')]);
        } catch (CoachingCreditCheckFailedException) {
            $message = __('statamic-booking::native.booking_unavailable');

            return $request->expectsJson()
                ? response()->json(['message' => $message], 503)
                : back()->withInput()->withErrors(['start' => $message]);
        } catch (CheckoutRefusedException $e) {
            throw ValidationException::withMessages(['start' => $e->getMessage()]);
        } catch (CheckoutFailedException $e) {
            report($e);
            $message = __('statamic-booking::native.checkout_failed');

            return $request->expectsJson()
                ? response()->json(['message' => $message], 502)
                : back()->withInput()->withErrors(['start' => $message]);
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
                : back()->with('statamic-booking.check_email', $event->handle);
        }

        $booking = $result['booking'];
        if ($url = $this->successRedirect($booking)) {
            return $request->expectsJson()
                ? response()->json(['status' => $booking->status, 'redirect_url' => $url])->header('Cache-Control', 'no-store')
                : redirect()->away($url, headers: ['Referrer-Policy' => 'no-referrer']);
        }

        return $this->bookingResponse($request, $booking, $result['token']);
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

    private function managePage(Request $request, string $token, bool $confirmingCancellation): Response|RedirectResponse
    {
        $booking = $this->byToken($token);
        $liveType = $booking->eventType;
        $type = $booking->snapshot($liveType);
        $timezone = $booking->timezone ?? Schedule::current()->timezone;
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
        $canReschedule = $canManage && $liveType?->active && $this->bookings->canMovePayment($booking);
        $showSlots = ! $confirmingCancellation && $canReschedule && $request->boolean('reschedule');
        $slots = [];

        if ($showSlots) {
            $today = CarbonImmutable::now(Schedule::current()->timezone)->startOfDay();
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
            $this->bookings->cancel($booking);
        } catch (CancelNotAllowedException) {
            return $this->conflict($request, 'closed', $token);
        }

        return $this->bookingResponse($request, $booking->refresh(), $token);
    }

    public function reschedule(Request $request, string $token): JsonResponse|RedirectResponse
    {
        $booking = $this->byToken($token);
        if (! $this->bookings->canMovePayment($booking)) {
            throw ValidationException::withMessages(['start' => __('statamic-booking::native.paid')]);
        }

        try {
            $result = $this->bookings->reschedule($booking, $this->start($request));
        } catch (SlotTakenException) {
            return $this->conflict($request, FeedHealth::anyBlocking() ? 'picker_unavailable' : 'slot_taken', $token);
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
        ])['start'];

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
        if ($type === null || $url === null || filter_var($url, FILTER_VALIDATE_URL) === false
            || ! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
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

        $redirect->withErrors(['start' => $message])->withInput();

        // Back to the calendar the guest was using, not to the top of the page.
        $anchor = (string) $request->input('_booking_calendar');
        if (preg_match('/^booking-calendar-[a-z0-9_-]+-\d+$/i', $anchor) === 1) {
            $redirect->withFragment($anchor);
        }

        return $redirect;
    }
}
