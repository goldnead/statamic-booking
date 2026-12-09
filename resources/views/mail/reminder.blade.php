<x-mail::message>
{{ __('statamic-booking::native.reminder_subject', ['title' => $title]) }}

{{ $appointmentText }} ({{ $timezone }})

@if ($locationLabel)
{{ __('statamic-booking::native.reminder_location', ['location' => $locationLabel]) }}
@endif

@if ($meetingUrl)
<x-mail::button :url="$meetingUrl">
{{ __('statamic-booking::native.reminder_join') }}
</x-mail::button>
@endif

{{ __('statamic-booking::native.reminder_manage') }}
</x-mail::message>
