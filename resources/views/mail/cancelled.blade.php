<x-mail::message>
{{ __('statamic-booking::native.'.$bookingStatus.'_mail', ['title' => $title]) }}

{{ $appointment }}

@if ($refundDue)
{{ __('statamic-booking::native.refund_due') }}
@elseif (! empty($guestRefundDue))
{{ __('statamic-booking::native.refund_guest') }}
@endif

@if (isset($coachingNoticeHours))
{{ __('statamic-booking::native.coaching_cancellation', ['hours' => $coachingNoticeHours]) }}
@endif
</x-mail::message>
