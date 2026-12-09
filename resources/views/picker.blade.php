@php
    $t = fn (string $key, array $replace = []) => __('statamic-booking::native.picker_'.$key, $replace, $language);
    $id = 'booking-'.\Illuminate\Support\Str::uuid();
    $previous = !isset($embedProof) && old('_booking_type') === $event->handle && old('once') === ($once ?? null);
    $valueFor = fn (string $field) => isset($pickerInput) ? data_get($pickerInput, $field) : ($previous ? old($field) : null);
    $formErrors = isset($embedProof) ? $pickerErrors : ($previous ? ($errors ?? new \Illuminate\Support\ViewErrorBag()) : new \Illuminate\Support\ViewErrorBag());
@endphp
@if (empty($standalone))
    <link rel="stylesheet" href="{{ $css }}">
@endif
<script type="module" src="{{ $js }}"></script>
<form method="post" action="{{ $embedAction ?? route('statamic-booking.native.book', $event->handle) }}"
    class="booking-picker {{ $class }}" lang="{{ $locale }}" data-booking-picker
    data-slots="{{ route('statamic-booking.native.slots', $event->handle) }}"
    data-first="{{ $first->toDateString() }}" data-last="{{ $last->toDateString() }}"
    data-limit="{{ $limit->toDateString() }}" data-days="{{ $days }}"
    data-empty="{{ $unavailable ? $t('unavailable') : $t('empty', ['days' => $days]) }}" data-empty-page="{{ $t('empty_page') }}"
    data-loading="{{ $t('loading') }}" data-error="{{ $t('error') }}"
    data-conflict="{{ $t('conflict') }}" data-validation="{{ $t('validation') }}"
    data-check-email="{{ $t('check_email') }}" data-unavailable="{{ $t('unavailable') }}">
    @if (isset($embedProof))
        <input type="hidden" name="_embed_proof" value="{{ $embedProof }}">
    @else
        @csrf
    @endif
    @if (isset($once))
        <input type="hidden" name="once" value="{{ $once }}">
        <input type="hidden" name="_booking_month" value="{{ $first->format('Y-m') }}">
    @endif
    @if (!isset($embedProof) && session('statamic-booking.check_email') === $event->handle)
        <p role="status">{{ $t('check_email') }}</p>
    @endif
    @if (!empty($bookingError))
        <p role="alert">{{ $bookingError }}</p>
    @endif
    <input type="hidden" name="_booking_type" value="{{ $event->handle }}">
    <input type="hidden" name="timezone" value="{{ $timezone }}">
    <label class="booking-picker__trap" aria-hidden="true">
        Website <input type="text" name="website" tabindex="-1" autocomplete="off">
    </label>

    @if ($event->price_cents !== null)
        <p>{{ \Illuminate\Support\Number::currency($event->price_cents / 100, $event->getAttribute('currency'), $locale) }}</p>
    @endif
    @if ($event->requires_confirmation)
        <p>{{ $t('confirmation') }}</p>
    @endif

    <p>{{ $t('timezone') }} <span data-zone>{{ $timezone }}</span></p>
    <div class="booking-picker__navigation" data-navigation hidden>
        <button type="button" data-previous disabled aria-label="{{ $t('previous') }}">←</button>
        <span data-range aria-live="polite"></span>
        <button type="button" data-next aria-label="{{ $t('next') }}">→</button>
    </div>
    <div class="booking-picker__days" data-day-list role="group" aria-label="{{ $t('days') }}" hidden></div>
    <div data-slot-list>
        @forelse ($slots as $group)
            <fieldset>
                <legend>{{ $group['day'] }}</legend>
                <div class="booking-picker__times">
                    @foreach ($group['times'] as $start => $time)
                        <label>
                            <input type="radio" name="start" value="{{ $start }}" required
                                aria-describedby="{{ $id }}-start" @checked($valueFor('start') === $start)>
                            <span>{{ $time }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @empty
            <p>{{ $unavailable ? $t('unavailable') : $t('empty', ['days' => $days]) }}</p>
        @endforelse
    </div>
    <p id="{{ $id }}-start" data-field-error="start" @if (!$formErrors->has('start')) hidden @endif>{{ $formErrors->first('start') }}</p>

    @foreach (['name' => 'text', 'email' => 'email'] as $field => $inputType)
        <div>
            <label for="{{ $id }}-{{ $field }}">{{ $t($field) }}</label>
            <input id="{{ $id }}-{{ $field }}" type="{{ $inputType }}" name="{{ $field }}"
                autocomplete="{{ $field }}" maxlength="255" required
                aria-describedby="{{ $id }}-{{ $field }}-error"
                value="{{ is_string($valueFor($field)) ? $valueFor($field) : '' }}">
            <p id="{{ $id }}-{{ $field }}-error" data-field-error="{{ $field }}"
                @if (!$formErrors->has($field)) hidden @endif>{{ $formErrors->first($field) }}</p>
        </div>
    @endforeach

    @foreach ($event->questions ?? [] as $question)
        @php
            $field = 'answers.'.$question['handle'];
            $questionId = $id.'-answer-'.$loop->index;
            $name = 'answers['.$question['handle'].']';
            $value = $valueFor($field);
            $value = is_scalar($value) ? (string) $value : '';
            $required = $question['required'] ?? false;
        @endphp
        <div>
            <label for="{{ $questionId }}">{{ $question['label'] }}</label>
            @if ($question['type'] === 'textarea')
                <textarea id="{{ $questionId }}" name="{{ $name }}" aria-describedby="{{ $questionId }}-error"
                    @required($required)>{{ $value }}</textarea>
            @elseif ($question['type'] === 'select')
                <select id="{{ $questionId }}" name="{{ $name }}" aria-describedby="{{ $questionId }}-error" @required($required)>
                    <option value="">{{ $t('choose') }}</option>
                    @foreach ($question['options'] ?? [] as $option)
                        <option value="{{ $option }}" @selected($value === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            @elseif ($question['type'] === 'checkbox')
                <input id="{{ $questionId }}" type="checkbox" name="{{ $name }}" value="1"
                    aria-describedby="{{ $questionId }}-error" @checked($value === '1') @required($required)>
            @else
                <input id="{{ $questionId }}" type="{{ $question['type'] === 'email' ? 'email' : 'text' }}"
                    name="{{ $name }}" value="{{ $value }}" aria-describedby="{{ $questionId }}-error" @required($required)>
            @endif
            <p id="{{ $questionId }}-error" data-field-error="{{ $field }}"
                @if (!$formErrors->has($field)) hidden @endif>{{ $formErrors->first($field) }}</p>
        </div>
    @endforeach

    <p data-status aria-live="polite" tabindex="-1"></p>
    <button type="submit" @disabled(!$slots)>{{ $t($event->price_cents !== null ? 'pay' : 'book') }}</button>
</form>
