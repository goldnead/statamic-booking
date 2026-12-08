<x-mail::message>
{{ __('statamic-booking::native.'.$bookingStatus.'_mail', ['title' => $title]) }}

{{ $appointment }}

@if ($refundDue)
{{ __('statamic-booking::native.refund_due') }}
@elseif (! empty($guestRefundDue))
{{ __('statamic-booking::native.refund_guest') }}
@endif
</x-mail::message>
