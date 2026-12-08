<x-mail::message>
{{ $title }}

{{ $appointment }}

{{ __('statamic-booking::native.status_'.$bookingStatus) }}

{!! \Goldnead\StatamicBooking\Support\MailText::markdown($guestName) !!} ({!! \Goldnead\StatamicBooking\Support\MailText::markdown($guestEmail) !!})
@if (! empty($notice))
{{ $notice }}
@endif
</x-mail::message>
