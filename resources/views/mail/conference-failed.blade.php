<x-mail::message>
{{ __('statamic-booking::native.conference_failed_intro', ['title' => $title]) }}

{{ $appointmentText }} ({{ $timezone }})

{!! \Goldnead\StatamicBooking\Support\MailText::markdown($guestName) !!}

{{ $reason }}
</x-mail::message>
