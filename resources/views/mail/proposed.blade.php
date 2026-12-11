<x-mail::message>
{{ __('statamic-booking::native.proposed_mail', ['title' => $title]) }}

@if ($note !== '')
{!! nl2br(e($note), false) !!}
@endif

@foreach ($choices as $choice)
<x-mail::button :url="$choice['url']">{{ $choice['label'] }}</x-mail::button>
@endforeach

[{{ __('statamic-booking::native.proposal_none') }}]({{ $bookingUrl }})
</x-mail::message>
