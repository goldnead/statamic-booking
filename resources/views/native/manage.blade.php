<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @if ($booking->status === \Goldnead\StatamicBooking\Models\Booking::STATUS_HELD)
        <meta http-equiv="refresh" content="5">
    @endif
    <title>{{ __('statamic-booking::native.manage') }}</title>
    <style>
        body { font: 1rem/1.5 system-ui, sans-serif; max-width: 40rem; margin: 3rem auto; padding: 0 1rem; }
        button { font: inherit; padding: .35rem .7rem; }
        li { margin-bottom: .4rem; }
    </style>
</head>
<body>
<main>
    <h1>{{ $type?->title ?? __('statamic-booking::native.manage') }}</h1>
    <p>{{ $booking->scheduled_at?->copy()->setTimezone($timezone)->format('Y-m-d H:i T') }}</p>
    @unless ($booking->isExpiredHold())
        <p>{{ __('statamic-booking::native.status_'.$booking->status) }}</p>
    @endunless

    @foreach ($errors->all() as $error)
        <p role="alert">{{ $error }}</p>
    @endforeach

    @if ($booking->status === \Goldnead\StatamicBooking\Models\Booking::STATUS_HELD)
        <p>{{ __('statamic-booking::native.payment_pending') }}</p>
    @elseif ($booking->isExpiredHold())
        <p>{{ __('statamic-booking::native.payment_unsuccessful') }}</p>
    @elseif ($canCancel || $canManage)
        @if ($canCancel)
            @if ($coachingMoveClosed)
                <p>{{ __('statamic-booking::native.'.($coachingCreditForfeited ? 'coaching_move_closed_forfeit' : 'coaching_move_closed')) }}</p>
            @endif
            @if ($coachingNoticeHours !== null && ! $coachingCreditForfeited)
                <p>{{ __('statamic-booking::native.coaching_cancellation', ['hours' => $coachingNoticeHours]) }}</p>
            @endif
            <form method="post" action="{{ route('statamic-booking.native.cancel', ['token' => $token]) }}">
                @csrf
                <button type="submit">{{ __('statamic-booking::native.cancel') }}</button>
            </form>
        @endif
        @if ($canManage && $type->active && $type->price_cents === null && ! isset($booking->meta['payment_id']))
            <p><a href="{{ route('statamic-booking.native.manage', ['token' => $token, 'reschedule' => 1]) }}">{{ __('statamic-booking::native.reschedule') }}</a></p>
        @endif
        @if ($showSlots)
            @if ($slots === [])
                <p>{{ __('statamic-booking::native.no_slots') }}</p>
            @else
                <ul>
                    @foreach ($slots as $slot)
                        <li>
                            <form method="post" action="{{ route('statamic-booking.native.reschedule', ['token' => $token]) }}">
                                @csrf
                                <input type="hidden" name="start" value="{{ $slot['start']->toIso8601ZuluString() }}">
                                <button type="submit">{{ $slot['start']->setTimezone($timezone)->format('Y-m-d H:i T') }}</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        @endif
    @else
        <p>{{ __('statamic-booking::native.closed') }}</p>
    @endif
</main>
</body>
</html>
