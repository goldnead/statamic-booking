<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @if ($booking->status === \Goldnead\StatamicBooking\Models\Booking::STATUS_HELD)
        <meta http-equiv="refresh" content="5">
    @endif
    <title>{{ $type?->title ?? __('statamic-booking::native.manage') }}</title>
    <link rel="stylesheet" href="{{ $css }}">
</head>
<body class="booking-manage">
<main>
    @php
        $formatDate = fn ($date) => $date->copy()->setTimezone($timezone)->locale(app()->getLocale())->isoFormat(__('statamic-booking::native.manage_date')).' ('.$timezone.')';
    @endphp
    <h1>{{ $type?->title ?? __('statamic-booking::native.manage') }}</h1>
    @if ($booking->scheduled_at)
        <p><time datetime="{{ $booking->scheduled_at->toIso8601String() }}">{{ $formatDate($booking->scheduled_at) }}</time></p>
    @endif
    <p><strong>{{ __('statamic-booking::native.status_label') }}</strong> {{ __('statamic-booking::native.status_'.($booking->isExpiredHold() ? 'expired' : $booking->status)) }}</p>
    @if ($booking->status === \Goldnead\StatamicBooking\Models\Booking::STATUS_CANCELLED)
        <p>{{ __('statamic-booking::native.cancelled_guest') }}</p>
    @endif

    @foreach ($errors->all() as $error)
        <p role="alert">{{ $error }}</p>
    @endforeach

    @if ($booking->status === \Goldnead\StatamicBooking\Models\Booking::STATUS_HELD)
        <p>{{ __('statamic-booking::native.payment_pending') }}</p>
    @elseif ($booking->isExpiredHold())
        <p>{{ __('statamic-booking::native.payment_unsuccessful') }}</p>
    @elseif ($confirmingCancellation)
        <h2>{{ __('statamic-booking::native.cancel_question') }}</h2>
        @if ($coachingNoticeHours !== null)
            <p>{{ __('statamic-booking::native.coaching_cancellation', ['hours' => $coachingNoticeHours]) }}</p>
        @endif
        <form method="post" action="{{ route('statamic-booking.native.cancel', ['token' => $token]) }}">
            @csrf
            <button type="submit">{{ __('statamic-booking::native.cancel_confirm') }}</button>
        </form>
        <p><a href="{{ route('statamic-booking.native.manage', ['token' => $token]) }}">{{ __('statamic-booking::native.back_to_manage') }}</a></p>
    @elseif ($canCancel || $canManage)
        @if ($canCancel)
            @if ($coachingMoveClosed)
                <p>{{ __('statamic-booking::native.'.($coachingCreditForfeited ? 'coaching_move_closed_forfeit' : 'coaching_move_closed')) }}</p>
            @endif
            @if ($coachingNoticeHours !== null && ! $coachingCreditForfeited)
                <p>{{ __('statamic-booking::native.coaching_cancellation', ['hours' => $coachingNoticeHours]) }}</p>
            @endif
            <p><a href="{{ route('statamic-booking.native.confirm-cancellation', ['token' => $token]) }}">{{ __('statamic-booking::native.cancel') }}</a></p>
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
                                <button type="submit">{{ $formatDate($slot['start']) }}</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        @endif
    @elseif ($cancellationHours !== null)
        <p>{{ trans_choice('statamic-booking::native.cancel_deadline', $cancellationHours, ['hours' => $cancellationHours]) }}</p>
        @if ($contactEmail !== '')
            <p>{{ __('statamic-booking::native.contact') }} <a href="mailto:{{ $contactEmail }}">{{ $contactEmail }}</a></p>
        @else
            <p>{{ __('statamic-booking::native.contact_direct') }}</p>
        @endif
    @elseif ($booking->status !== \Goldnead\StatamicBooking\Models\Booking::STATUS_CANCELLED)
        <p>{{ __('statamic-booking::native.closed') }}</p>
    @endif
</main>
</body>
</html>
