<x-mail::message>
{{ __('statamic-booking::native.'.$bookingStatus.'_mail', ['title' => $title]) }}

{{ $appointmentText }} ({{ $timezone }})

@if ($refundDue)
{{ __('statamic-booking::native.refund_due') }}
@elseif (! empty($guestRefundDue))
{{ __('statamic-booking::native.refund_guest') }}
@endif

@if (isset($coachingCreditEffect))
{{ __('statamic-booking::native.'.$coachingCreditEffect) }}
@endif
</x-mail::message>
