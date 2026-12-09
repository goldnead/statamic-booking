@php
    $t = fn (string $key, array $replace = []) => __('statamic-booking::native.picker_'.$key, $replace, $language);
    $c = fn (string $key, array $replace = []) => __('statamic-booking::native.calendar_'.$key, $replace, $language);
    $instance = 'booking-calendar-'.$event->handle;
    $index = request()->attributes->get($instance, 0) + 1;
    request()->attributes->set($instance, $index);
    $id = $instance.'-'.$index;
    $previous = old('_booking_calendar') === $id;
    $formErrors = $previous ? ($errors ?? new \Illuminate\Support\ViewErrorBag()) : new \Illuminate\Support\ViewErrorBag();
    $link = fn (string $month, ?string $day = null) => request()->url().'?'.\Illuminate\Support\Arr::query(
        array_filter(array_replace(request()->query(), ['booking_month' => $month, 'booking_day' => $day]), fn ($value) => $value !== null)
    ).'#'.$id;
    $times = $slots[$selected] ?? [];
@endphp
<link rel="stylesheet" href="{{ $css }}">
<script type="module" src="{{ $js }}"></script>
<section id="{{ $id }}" class="booking-calendar {{ $class }}" lang="{{ $locale }}" data-booking-calendar
    data-slots="{{ route('statamic-booking.native.slots', $event->handle) }}"
    data-month="{{ $month }}" data-today="{{ $today->toDateString() }}" data-limit="{{ $lastMonth }}"
    data-week-start="{{ $weekStart }}" data-selected="{{ $selected }}"
    data-empty="{{ $t('empty_page') }}" data-choose-day="{{ $c('choose_day') }}"
    data-no-times="{{ $c('no_times') }}" data-one-time="{{ $c('one_time') }}" data-many-times="{{ $c('many_times') }}"
    data-loading="{{ $t('loading') }}" data-error="{{ $t('error') }}"
    data-conflict="{{ $t('conflict') }}" data-validation="{{ $t('validation') }}"
    data-check-email="{{ $t('check_email') }}" data-unavailable="{{ $t('unavailable') }}">

    {{-- Month navigation and day grid --}}
    <nav class="booking-calendar__navigation" aria-label="{{ $t('days') }}">
        @foreach ([-1 => 'previous', 1 => 'next'] as $step => $direction)
            @php
                $target = $first->addMonths($step)->format('Y-m');
            @endphp
            <a data-step="{{ $step }}" role="link" tabindex="0" aria-label="{{ $c($direction) }}"
                @if ($target >= $currentMonth && $target <= $lastMonth) href="{{ $link($target) }}"
                @else aria-disabled="true" @endif>{{ $step < 0 ? '←' : '→' }}</a>
        @endforeach
    </nav>
    <table role="grid" aria-labelledby="{{ $id }}-month">
        <caption id="{{ $id }}-month" aria-live="polite">{{ $first->isoFormat('MMMM YYYY') }}</caption>
        <thead><tr>
            @for ($column = 0; $column < 7; $column++)
                <th scope="col" abbr="{{ $gridStart->addDays($column)->isoFormat('dddd') }}">{{ $gridStart->addDays($column)->isoFormat('dd') }}</th>
            @endfor
        </tr></thead>
        <tbody>
            @for ($week = $gridStart; $week <= $gridEnd; $week = $week->addWeek())
                <tr>
                    @for ($column = 0; $column < 7; $column++)
                        @php
                            $day = $week->addDays($column);
                            $date = $day->toDateString();
                            $count = count($slots[$date] ?? []);
                            $label = $day->isoFormat('dddd, LL').', '.match ($count) {
                                0 => $c('no_times'),
                                1 => $c('one_time', ['count' => $count]),
                                default => $c('many_times', ['count' => $count]),
                            };
                        @endphp
                        <td @if ($date === $selected) aria-selected="true" @endif>
                            @if ($day->format('Y-m') === $month)
                                @if ($count)
                                    <a data-day="{{ $date }}" href="{{ $link($month, $date) }}" aria-label="{{ $label }}"
                                        @if ($date === $selected) aria-describedby="{{ $id }}-chosen" @endif
                                        @if ($day->isSameDay($today)) aria-current="date" @endif>
                                        {{ $day->day }} <small aria-hidden="true">{{ $count }}</small>
                                    </a>
                                @else
                                    <span role="link" data-day="{{ $date }}" aria-label="{{ $label }}" aria-disabled="true"
                                        @if ($day->isSameDay($today)) aria-current="date" @endif>
                                        {{ $day->day }}
                                    </span>
                                @endif
                            @endif
                        </td>
                    @endfor
                </tr>
            @endfor
        </tbody>
    </table>

    {{-- Available times and booking form --}}
    <form method="post" action="{{ route('statamic-booking.native.book', $event->handle) }}">
        @csrf
        <input type="hidden" name="_booking_calendar" value="{{ $id }}">
        <input type="hidden" name="timezone" value="{{ $timezone }}">
        <label class="booking-calendar__trap" aria-hidden="true">
            Website <input type="text" name="website" tabindex="-1" autocomplete="off">
        </label>
        @if ($event->price_cents !== null)
            <p>{{ \Illuminate\Support\Number::currency($event->price_cents / 100, $event->getAttribute('currency'), $locale) }}</p>
        @endif
        @if ($event->requires_confirmation)
            <p>{{ $t('confirmation') }}</p>
        @endif
        <p>{{ $t('timezone') }} <span data-zone>{{ $timezone }}</span></p>
        <template data-time><label><input type="radio" name="start" required aria-describedby="{{ $id }}-start"></label></template>
        <div data-slot-list>
            @if ($times)
                <fieldset>
                    <legend id="{{ $id }}-chosen">{{ \Carbon\CarbonImmutable::parse($selected, $timezone)->locale($locale)->isoFormat('LL') }}</legend>
                    <div class="booking-calendar__times">
                        @foreach ($times as $start => $time)
                            <label>
                                <input type="radio" name="start" value="{{ $start }}" required
                                    aria-describedby="{{ $id }}-start" @checked($previous && old('start') === $start)>
                                {{ $time }}
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @else
                <p>{{ $unavailable ? $t('unavailable') : ($slots ? $c('choose_day') : $t('empty_page')) }}</p>
            @endif
        </div>
        <p id="{{ $id }}-start" data-field-error="start" @if (!$formErrors->has('start')) hidden @endif>{{ $formErrors->first('start') }}</p>

        {{-- Guest details and event-specific questions --}}
        @foreach (['name' => 'text', 'email' => 'email'] as $field => $inputType)
            <div>
                <label for="{{ $id }}-{{ $field }}">{{ $t($field) }}</label>
                <input id="{{ $id }}-{{ $field }}" type="{{ $inputType }}" name="{{ $field }}"
                    autocomplete="{{ $field }}" maxlength="200" required
                    aria-describedby="{{ $id }}-{{ $field }}-error"
                    value="{{ $previous && is_string(old($field)) ? old($field) : '' }}">
                <p id="{{ $id }}-{{ $field }}-error" data-field-error="{{ $field }}"
                    @if (!$formErrors->has($field)) hidden @endif>{{ $formErrors->first($field) }}</p>
            </div>
        @endforeach

        @foreach ($event->questions ?? [] as $question)
            @php
                $field = 'answers.'.$question['handle'];
                $questionId = $id.'-answer-'.$loop->index;
                $name = 'answers['.$question['handle'].']';
                $value = $previous ? old($field) : null;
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
        <p data-status aria-live="polite">@if (session('statamic-booking.check_email') === $event->handle){{ $t('check_email') }}@endif</p>
        <button type="submit" @disabled(!$times)>{{ $t($event->price_cents !== null ? 'pay' : 'book') }}</button>
    </form>
</section>
