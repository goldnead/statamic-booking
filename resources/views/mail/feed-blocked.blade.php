<x-mail::message>
@if ($since === null)
{!! __('statamic-booking::native.feed_blocked_never', ['label' => \Goldnead\StatamicBooking\Support\MailText::markdown($label)]) !!}
@else
{!! __('statamic-booking::native.feed_blocked_since', ['label' => \Goldnead\StatamicBooking\Support\MailText::markdown($label), 'since' => $since]) !!}
@endif

{{ __('statamic-booking::native.feed_blocked_effect') }}

@if ($lastError !== null)
{!! __('statamic-booking::native.feed_blocked_error', ['error' => \Goldnead\StatamicBooking\Support\MailText::markdown($lastError)]) !!}
@endif

<x-mail::button :url="$calendarUrl">
{{ __('statamic-booking::native.feed_blocked_action') }}
</x-mail::button>
</x-mail::message>
