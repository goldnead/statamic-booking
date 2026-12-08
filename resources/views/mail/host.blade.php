<x-mail::message>
{{ $title }}

{{ $appointment }}

{{ __('statamic-booking::native.status_'.$bookingStatus) }}

{{ $guestName }} ({{ $guestEmail }})
</x-mail::message>
