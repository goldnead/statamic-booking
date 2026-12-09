@php
    $t = fn (string $key, array $replace = []) => __('statamic-booking::native.picker_'.$key, $replace, $language);
    $c = fn (string $key, array $replace = []) => __('statamic-booking::native.calendar_'.$key, $replace, $language);
    $instance = 'booking-calendar-'.$event->handle;
    $index = request()->attributes->get($instance, 0) + 1;
    request()->attributes->set($instance, $index);
    $id = $instance.'-'.$index;
    // On the embed page (no session) the form carries a proof, and input and errors come from the page, not from the session.
    $embedded = isset($embedProof);
    $previous = !$embedded && old('_booking_calendar') === $id;
    $valueFor = fn (string $field) => isset($pickerInput) ? data_get($pickerInput, $field) : ($previous ? old($field) : null);
    $formErrors = $embedded ? $pickerErrors : ($previous ? ($errors ?? new \Illuminate\Support\ViewErrorBag()) : new \Illuminate\Support\ViewErrorBag());
    $link = fn (string $month, ?string $day = null) => isset($embedLink) ? $embedLink($month, $day).'#'.$id : request()->url().'?'.\Illuminate\Support\Arr::query(
        array_filter(array_replace(request()->query(), ['booking_month' => $month, 'booking_day' => $day]), fn ($value) => $value !== null)
    ).'#'.$id;
    $times = $slots[$selected] ?? [];
    // Seats are only known for a group appointment; a single one renders as it always did.
    $seats ??= [];
    $seatsLeft = fn (int $count) => trans_choice('statamic-booking::native.picker_seats_left', $count, [], $language);
    [$seatsOne, $seatsMany] = array_pad(explode('|', __('statamic-booking::native.picker_seats_left', [], $language)), 2, '');
    // Layout options (tag parameters `steps`, `intro`, `counts`); a view published before they existed gets the old defaults.
    $steps ??= false;
    $intro ??= '';
    $counts ??= true;
    // Times grouped by part of the day, in the schedule's zone (the script regroups them in the guest's zone).
    $partNames = [$c('part_morning'), $c('part_afternoon'), $c('part_evening')];
    $partOf = fn (string $start) => ($hour = \Carbon\CarbonImmutable::parse($start)->setTimezone($timezone)->hour) < 12 ? 0 : ($hour < 18 ? 1 : 2);
@endphp
{!! empty($standalone) ? '<link rel="stylesheet" href="'.e($css).'">' : '' !!}
<script type="module" src="{{ $js }}"></script>
<section id="{{ $id }}" class="booking-calendar {{ $class }}@if ($intro !== '') booking-calendar--split @endif @if (!$counts) booking-calendar--no-counts @endif" lang="{{ $locale }}" data-booking-calendar
    data-parts="{{ implode('|', $partNames) }}"
    data-slots="{{ route('statamic-booking.native.slots', $event->handle) }}"
    data-month="{{ $month }}" data-today="{{ $today->toDateString() }}" data-limit="{{ $lastMonth }}"
    data-week-start="{{ $weekStart }}" data-selected="{{ $selected }}"
    data-empty="{{ $t('empty_page') }}" data-choose-day="{{ $c('choose_day') }}"
    data-no-times="{{ $c('no_times') }}" data-one-time="{{ $c('one_time') }}" data-many-times="{{ $c('many_times') }}"
    data-loading="{{ $t('loading') }}" data-error="{{ $t('error') }}"
    data-conflict="{{ $t('conflict') }}" data-validation="{{ $t('validation') }}" data-messages="{{ json_encode(array_map(fn ($key) => __('statamic-booking::native.validation_'.$key, [], $language), ['start' => 'start', 'name' => 'name', 'email' => 'email', 'accepted' => 'accepted', 'required' => 'required'])) }}"
    data-check-email="{{ $t('check_email') }}" data-unavailable="{{ $t('unavailable') }}"@if ($event->isGroup()) data-seats-one="{{ $seatsOne }}" data-seats-many="{{ $seatsMany }}"@endif>

    @if ($intro !== '')
        {{-- Trusted markup from the template (tag parameter `intro`): the context beside the booking flow. --}}
        <div class="booking-calendar__intro">{!! $intro !!}</div>
    @endif
    <div class="booking-calendar__flow">
    @if ($steps)
        {{-- One row above the flow: day, time, details, joined by a line; a done step shows a drawn tick. --}}
        <ol class="booking-calendar__steps">
            @foreach (['day', 'time', 'details'] as $stage)
                <li data-stage="{{ $stage }}" @if ($stage === 'day' && $selected) data-done @endif>{{ $c('step_'.$stage) }}<svg viewBox="0 0 64 50" aria-hidden="true" focusable="false"><path pathLength="1" d="M6 28C10 31 15 37 22 45.5C28 34 44 14 60.5 3.2"/></svg></li>
            @endforeach
        </ol>
    @endif
    <div class="booking-calendar__body">
    @include('statamic-booking::native.duration')
    {{-- Month navigation and day grid --}}
    <div class="booking-calendar__days">
    <div class="booking-calendar__month">
    <nav class="booking-calendar__navigation" aria-label="{{ $t('days') }}">
        @foreach ([-1 => 'previous', 1 => 'next'] as $step => $direction)
            @php
                $target = $first->addMonths($step)->format('Y-m');
            @endphp
            {{-- An available arrow is a plain link (focusable by itself). One past the booking horizon has no href,
                 so it is no link and no tab stop; it is hidden from assistive technology rather than announced as a dead link. --}}
            <a data-step="{{ $step }}" aria-label="{{ $c($direction) }}"
                @if ($target >= $currentMonth && $target <= $lastMonth) href="{{ $link($target) }}"
                @else aria-disabled="true" aria-hidden="true" @endif>{{ $step < 0 ? '←' : '→' }}</a>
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
                                    {{-- No times: not a link. A disabled button stays a focus stop of the grid (the script sets the
                                         tabindex), is announced as unavailable and has nothing to activate. --}}
                                    <span role="button" data-day="{{ $date }}" aria-label="{{ $label }}" aria-disabled="true"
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
    </div>
    </div>

    {{-- Available times and booking form --}}
    <form method="post" action="{{ $embedAction ?? route('statamic-booking.native.book', $event->handle) }}" data-booking-form>
        {!! $embedded ? '<input type="hidden" name="_embed_proof" value="'.e($embedProof).'">' : csrf_field() !!}<input type="hidden" name="_booking_calendar" value="{{ $id }}">
        <input type="hidden" name="_booking_type" value="{{ $event->handle }}">
        <input type="hidden" name="language" value="{{ $language }}">
        @if (count($event->durations ?? []) > 1)
            <input type="hidden" name="duration" value="{{ $selection->duration_minutes }}">
            <p id="{{ $id }}-duration-error" data-field-error="duration" role="alert" @if (!$formErrors->has('duration')) hidden @endif>{{ $formErrors->first('duration') }}</p>
        @endif
        <label class="booking-calendar__trap" aria-hidden="true">
            {{ $t('trap') }} <input type="text" name="website" tabindex="-1" autocomplete="off">
        </label>
        <div class="booking-calendar__when">
        @if (!empty($bookingError))<p role="alert">{{ $bookingError }}</p>@endif
        @if ($event->price_cents !== null && count($event->durations ?? []) <= 1)
            <p>{{ \Illuminate\Support\Number::currency($event->price_cents / 100, $event->getAttribute('currency'), $locale) }}</p>
        @endif
        @include('statamic-booking::native.timezone')
        <template data-time><label><input type="radio" name="start" required aria-describedby="{{ $id }}-start"></label></template>
        <div data-slot-list aria-live="polite" data-loading="{{ $t('loading') }}">
            @if ($times)
                <fieldset>
                    <legend id="{{ $id }}-chosen">{{ \Carbon\CarbonImmutable::parse($selected, $timezone)->locale($locale)->isoFormat('dddd, LL') }}</legend>
                    <div class="booking-calendar__times">
                        @php $lastPart = null; @endphp
                        @foreach ($times as $start => $time)
                            @if (($part = $partOf($start)) !== $lastPart)
                                <span data-part>{{ $partNames[$lastPart = $part] }}</span>
                            @endif
                            <label style="--i:{{ $loop->index }}">
                                <input type="radio" name="start" value="{{ $start }}" required
                                    aria-describedby="{{ $id }}-start" @checked($valueFor('start') === $start)>
                                {{ $time }}{!! isset($seats[$start]) ? ' <small data-seats>'.e($seatsLeft($seats[$start])).'</small>' : '' !!}
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @else
                <p>{{ $unavailable ? $t('unavailable') : ($slots ? $c('choose_day') : $t('empty_page')) }}</p>
            @endif
        </div>
        <p id="{{ $id }}-start" data-field-error="start" role="alert" @if (!$formErrors->has('start')) hidden @endif>{{ $formErrors->first('start') }}</p>
        </div>

        {{-- Guest details and event-specific questions --}}
        <div class="booking-calendar__details">
        @foreach (['name' => 'text', 'email' => 'email'] as $field => $inputType)
            <div>
                <label for="{{ $id }}-{{ $field }}">{{ $t($field) }}</label>
                <input id="{{ $id }}-{{ $field }}" type="{{ $inputType }}" name="{{ $field }}"
                    autocomplete="{{ $field }}" maxlength="200" required
                    aria-describedby="{{ $id }}-{{ $field }}-error"
                    value="{{ is_string($valueFor($field)) ? $valueFor($field) : '' }}">
                <p id="{{ $id }}-{{ $field }}-error" data-field-error="{{ $field }}" role="alert"
                    @if (!$formErrors->has($field)) hidden @endif>{{ $formErrors->first($field) }}</p>
            </div>
        @endforeach

        @include('statamic-booking::native.questions')
        <p data-status aria-live="polite">@if (!$embedded && session('statamic-booking.check_email') === $event->handle){{ $t('check_email') }}@endif</p>
        <button type="submit" @disabled(!$times)>{{ $t($event->price_cents !== null ? 'pay' : 'book') }}</button>
        @if ($event->requires_confirmation)
            <p>{{ $t('confirmation') }}</p>
        @endif
        </div>
    </form>
    </div></div>
</section>
