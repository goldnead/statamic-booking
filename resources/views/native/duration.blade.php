@if (count($event->durations ?? []) > 1)
    {{-- The page's own address, not the request's: after a failed submit without JavaScript the page is the answer to a POST to .../submit.
         Only the address bar's query goes on, never what the POST carried (name, email, proof). --}}
    <form method="get" class="{{ $durationClass ?? '' }}" action="{{ ($durationAction ?? request()->url()) }}#{{ $id }}" data-duration-form>
        @foreach (\Illuminate\Support\Arr::except(request()->query(), ['booking_type', 'booking_duration']) as $key => $value)
            @if (is_scalar($value))
                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @endif
        @endforeach
        <input type="hidden" name="booking_type" value="{{ $event->handle }}">
        <label for="{{ $id }}-duration">{{ $t('duration') }}</label>
        <select id="{{ $id }}-duration" name="booking_duration" aria-describedby="{{ $id }}-duration-error">
            @foreach ($event->durations as $option)
                @php
                    $minutes = $t('duration_minutes', ['minutes' => $option['minutes']]);
                    $price = $option['price_cents'] === null
                        ? $t('free')
                        : \Illuminate\Support\Number::currency($option['price_cents'] / 100, $event->currency, $locale);
                @endphp
                <option value="{{ $option['minutes'] }}" @selected($selection->duration_minutes === $option['minutes'])>
                    {{ $option['label'] ? $option['label'].' · ' : '' }}{{ $minutes }} · {{ $price }}
                </option>
            @endforeach
        </select>
        <button type="submit" data-apply-duration>{{ $t('apply_duration') }}</button>
    </form>
@endif
