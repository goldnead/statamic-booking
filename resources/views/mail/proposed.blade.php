<x-mail::message>
{{ __('statamic-booking::native.proposed_mail', ['title' => $title]) }}

@if ($note !== '')
{!! nl2br(\Goldnead\StatamicBooking\Support\MailText::markdown($note), false) !!}
@endif

@foreach ($choices as $choice)
<x-mail::button :url="$choice['url']">{{ $choice['label'] }}</x-mail::button>
@endforeach

[{{ __('statamic-booking::native.proposal_none') }}]({{ $declineUrl ?? $bookingUrl }})
</x-mail::message>
