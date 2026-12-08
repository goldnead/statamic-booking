<x-mail::message>
{{ $title }}

{{ $appointment }}

{{ __('statamic-booking::native.status_'.$bookingStatus) }}

{{ $guestName }} ({{ $guestEmail }})
@if (! empty($notice))
{{ $notice }}
@endif
</x-mail::message>
