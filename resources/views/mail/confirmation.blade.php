<x-mail::message>
{{ __('statamic-booking::native.'.($bookingStatus === 'requested' ? 'requested' : 'confirmed'), ['title' => $title]) }}

{{ $appointmentText }} ({{ $timezone }})

@if ($location)
{!! \Goldnead\StatamicBooking\Support\MailText::markdown($location) !!}

@endif
@include('statamic-booking::mail.answers')
@if ($manageUrl)
<x-mail::button :url="$manageUrl">
{{ __('statamic-booking::native.manage') }}
</x-mail::button>
@else
{{ __('statamic-booking::native.use_original_link') }}
@endif
</x-mail::message>
