<!doctype html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <link rel="stylesheet" href="{{ $css }}">{!! isset($extraCss) ? '<link rel="stylesheet" href="'.e($extraCss).'">' : '' !!}
    @if (isset($frameJs))
        <script type="module" src="{{ $frameJs }}"></script>
    @endif
</head>
<body class="booking-standalone"
    @if (!empty($colors) || !empty($look)) style="@foreach (array_map(fn ($hex) => '#'.$hex, $colors ?? []) + ($look ?? []) as $name => $value)--booking-{{ $name }}:{{ $value }};@endforeach" @endif>
<main data-booking-page data-parent-origin="{{ $parentOrigin ?? '' }}">
    @if ($showTitle ?? true)<h1>{{ $title }}</h1>@endif
    @isset($gone)
        <p role="status">{{ $gone }}</p>
    @else
        @php
            $messages = [
                'booked' => __('statamic-booking::native.embed_booked'),
                'requested' => __('statamic-booking::native.embed_requested'),
                'held' => __('statamic-booking::native.embed_held'),
                'email' => __('statamic-booking::native.picker_check_email'),
            ];
            $resultKey = !empty($bookingResult['check_email']) ? 'email' : ($bookingResult['status'] ?? '');
        @endphp
        @if (empty($bookingResult) && !empty($calendarView))
            @include('statamic-booking::calendar', ['standalone' => true])
        @elseif (empty($bookingResult))
            <nav aria-label="{{ __('statamic-booking::native.picker_days') }}">
                <span>{{ $monthLabel }}</span>
                @if ($previousMonth)
                    <a href="{{ $previousMonth }}">{{ __('statamic-booking::native.picker_previous_month') }}</a>
                @endif
                @if ($nextMonth)
                    <a href="{{ $nextMonth }}">{{ __('statamic-booking::native.picker_next_month') }}</a>
                @endif
            </nav>
            @include('statamic-booking::picker', ['standalone' => true])
        @endif
        @if ($embedded)
            <section data-booking-confirmation tabindex="-1" @if (empty($bookingResult)) hidden @endif>
                <p role="status"
                    @foreach ($messages as $key => $message) data-{{ $key }}="{{ $message }}" @endforeach>{{ $messages[$resultKey] ?? '' }}</p>
                <a data-manage href="{{ $bookingResult['manage_url'] ?? '' }}" target="_blank" rel="noopener"
                    @if (empty($bookingResult['manage_url'])) hidden @endif>{{ __('statamic-booking::native.manage') }}</a>
                <a data-checkout href="{{ $bookingResult['checkout_url'] ?? '' }}" target="_blank" rel="noopener"
                    @if (empty($bookingResult['checkout_url'])) hidden @endif>{{ __('statamic-booking::native.embed_checkout') }}</a>
            </section>
        @endif
    @endisset
</main>
</body>
</html>
