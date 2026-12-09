<x-mail::message>
{{ __('statamic-booking::native.conference_failed_intro', ['title' => $title]) }}

{{ $appointment }} ({{ $timezone }})

{!! \Goldnead\StatamicBooking\Support\MailText::markdown($guestName) !!}

{{ $reason }}
</x-mail::message>
