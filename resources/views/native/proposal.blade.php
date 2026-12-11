@php
    $t = fn (string $key) => __('statamic-booking::native.'.$key, [], $language);
@endphp
<!doctype html>
<html lang="{{ $language }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $t('proposal_confirm') }}</title>
    <link rel="stylesheet" href="{{ $css }}">
</head>
<body class="booking-manage">
<main>
    <h1>{{ $type?->title ?? $t('proposal_confirm') }}</h1>
    @if ($start)
        <p><time datetime="{{ $start->toIso8601String() }}">{{ $start->setTimezone($timezone)->locale($language)->isoFormat($t('manage_date')) }}</time> ({{ $timezone }})</p>
        <form method="post" action="{{ route('statamic-booking.native.accept-proposal', ['token' => $token, 'choice' => $choice]) }}">
            @csrf
            <button type="submit">{{ $t('proposal_confirm') }}</button>
        </form>
    @else
        <p role="status">{{ $t('proposal_unavailable') }}</p>
    @endif
    <p><a href="{{ $bookingUrl }}">{{ $t($start ? 'proposal_none' : 'proposal_rebook') }}</a></p>
</main>
</body>
</html>
