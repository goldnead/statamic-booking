<x-mail::message>
{{ __('statamic-booking::native.meeting_link_intro', ['title' => $title]) }}

{{ $appointmentText }} ({{ $timezone }})

@if ($meetingUrl)
<x-mail::button :url="$meetingUrl">
{{ __('statamic-booking::native.reminder_join') }}
</x-mail::button>
@endif
</x-mail::message>
