<x-mail::message>
{{ $title }}

{{ $appointmentText }} ({{ $timezone }})

@if ($location)
{!! \Goldnead\StatamicBooking\Support\MailText::markdown($location) !!}

@endif

{{ __('statamic-booking::native.status_'.$bookingStatus) }}

{!! \Goldnead\StatamicBooking\Support\MailText::markdown($guestName) !!} ({!! \Goldnead\StatamicBooking\Support\MailText::markdown($guestEmail) !!})

@include('statamic-booking::mail.answers')
@if (! empty($notice))
{{ $notice }}
@endif
</x-mail::message>
