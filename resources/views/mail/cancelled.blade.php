<x-mail::message>
{{ __('statamic-booking::native.'.$bookingStatus.'_mail', ['title' => $title]) }}

{{ $appointment }}

@if ($refundDue)
{{ __('statamic-booking::native.refund_due') }}
@endif
</x-mail::message>
