@php
    $t = fn (string $key) => __('statamic-booking::native.'.$key, [], $language);
@endphp
<!doctype html>
<html lang="{{ $language }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $t('proposal_none') }}</title>
    <link rel="stylesheet" href="{{ $css }}">
</head>
<body class="booking-manage">
<main>
    <h1>{{ $t('proposal_none') }}</h1>
    @if ($canDecline)
        <form method="post" action="{{ route('statamic-booking.native.decline-proposals', ['token' => $token]) }}">
            @csrf
            <button type="submit">{{ $t('proposal_decline_confirm') }}</button>
        </form>
    @else
        <p role="status">{{ $t($declined ? 'proposals_declined' : 'proposal_unavailable') }}</p>
        <p><a href="{{ $bookingUrl }}">{{ $t('proposal_rebook') }}</a></p>
    @endif
</main>
</body>
</html>
