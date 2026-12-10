@php
    $language = \Goldnead\StatamicBooking\Support\Language::forBooking($booking);
    $t = fn (string $key, array $replace = []) => __('statamic-booking::native.'.$key, $replace, $language);
@endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', $language) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @if ($booking->status === \Goldnead\StatamicBooking\Models\Booking::STATUS_HELD)
        <meta http-equiv="refresh" content="5">
    @endif
    <title>{{ $type?->title ?? $t('manage') }}</title>
    <link rel="stylesheet" href="{{ $css }}">
</head>
<body class="booking-manage">
<main>
    @php
        $formatDate = fn ($date) => $date->copy()->setTimezone($timezone)->locale($language)->isoFormat($t('manage_date')).' ('.$timezone.')';
    @endphp
    <h1>{{ $type?->title ?? $t('manage') }}</h1>
    @if ($booking->scheduled_at)
        <p><time datetime="{{ $booking->scheduled_at->toIso8601String() }}">{{ $formatDate($booking->scheduled_at) }}</time></p>
    @endif
    @if ($location = \Goldnead\StatamicBooking\Native\Conference\Conference::location($booking, $type))
        <p>{{ $t('reminder_location', ['location' => $location]) }}</p>
    @endif
    @php
        $standing = ! $booking->isCancelled() && in_array($booking->status, [\Goldnead\StatamicBooking\Models\Booking::STATUS_BOOKED, \Goldnead\StatamicBooking\Models\Booking::STATUS_RESCHEDULED], true);
        $videoWanted = \Goldnead\StatamicBooking\Native\Conference\Conference::wants($booking) !== null;
    @endphp
    @if ($standing && preg_match('#^https?://#i', (string) $booking->meeting_url) === 1)
        <p><a href="{{ $booking->meeting_url }}" rel="noopener noreferrer">{{ $t('manage_join') }}</a></p>
    @elseif ($videoWanted)
        <p>{{ $t('manage_link_pending') }}</p>
    @endif
    <p><strong>{{ $t('status_label') }}</strong> {{ $t('status_'.($booking->isExpiredHold() ? 'expired' : $booking->status)) }}</p>
    @if ($booking->status === \Goldnead\StatamicBooking\Models\Booking::STATUS_CANCELLED)
        <p>{{ $t('cancelled_guest') }}</p>
    @endif

    @foreach ($errors->all() as $error)
        <p role="alert">{{ $error }}</p>
    @endforeach

    @if ($booking->status === \Goldnead\StatamicBooking\Models\Booking::STATUS_HELD)
        <p>{{ $t('payment_pending') }}</p>
    @elseif ($booking->isExpiredHold())
        <p>{{ $t('payment_unsuccessful') }}</p>
    @elseif ($confirmingCancellation)
        <h2>{{ $t('cancel_question') }}</h2>
        @if ($coachingNoticeHours !== null)
            <p>{{ $t('coaching_cancellation', ['hours' => $coachingNoticeHours]) }}</p>
        @endif
        <form method="post" action="{{ route('statamic-booking.native.cancel', ['token' => $token]) }}">
            @csrf
            <p><label>{{ $t('cancel_reason') }}<br><textarea name="reason" rows="3" maxlength="500"></textarea></label></p>
            <button type="submit">{{ $t('cancel_confirm') }}</button>
        </form>
        <p><a href="{{ route('statamic-booking.native.manage', ['token' => $token]) }}">{{ $t('back_to_manage') }}</a></p>
    @elseif ($canCancel || $canManage)
        @if ($canCancel)
            @if ($coachingMoveClosed)
                <p>{{ $t($coachingCreditForfeited ? 'coaching_move_closed_forfeit' : 'coaching_move_closed') }}</p>
            @endif
            @if ($coachingNoticeHours !== null && ! $coachingCreditForfeited)
                <p>{{ $t('coaching_cancellation', ['hours' => $coachingNoticeHours]) }}</p>
            @endif
            <p><a href="{{ route('statamic-booking.native.confirm-cancellation', ['token' => $token]) }}">{{ $t('cancel') }}</a></p>
        @endif
        @if ($canReschedule)
            <p><a href="{{ route('statamic-booking.native.manage', ['token' => $token, 'reschedule' => 1]) }}">{{ $t('reschedule') }}</a></p>
        @endif
        @if ($showSlots)
            @if ($slots === [])
                <p>{{ $t('no_slots') }}</p>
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
        <p>{{ trans_choice('statamic-booking::native.cancel_deadline', $cancellationHours, ['hours' => $cancellationHours], $language) }}</p>
        @if ($contactEmail !== '')
            <p>{{ $t('contact') }} <a href="mailto:{{ $contactEmail }}">{{ $contactEmail }}</a></p>
        @else
            <p>{{ $t('contact_direct') }}</p>
        @endif
    @elseif ($booking->status !== \Goldnead\StatamicBooking\Models\Booking::STATUS_CANCELLED)
        <p>{{ $t('closed') }}</p>
    @endif
</main>
</body>
</html>
