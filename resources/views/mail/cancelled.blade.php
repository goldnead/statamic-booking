<x-mail::message>
{{ __('statamic-booking::native.'.$bookingStatus.'_mail', ['title' => $title]) }}

{{ $appointment }}
</x-mail::message>
