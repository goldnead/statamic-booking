@foreach ($event->questions ?? [] as $question)
    @php
        $field = 'answers.'.$question['handle'];
        $questionId = $id.'-answer-'.$loop->index;
        $name = 'answers['.$question['handle'].']';
        $value = isset($valueFor) ? $valueFor($field) : ($previous ? old($field) : null);
        $required = $question['required'] ?? false;
        $checked = in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true);
        $value = is_scalar($value) ? (string) $value : '';
        $label = $question['label'].($required ? ' '.$t('required_field') : '');
    @endphp
    @if ($question['type'] === 'radio')
        <fieldset>
            <legend>{{ $label }}</legend>
            @foreach ($question['options'] ?? [] as $option)
                <label>
                    <input type="radio" name="{{ $name }}" value="{{ $option }}" aria-describedby="{{ $questionId }}-error"
                        @checked($value === $option) @required($required) @if ($formErrors->has($field)) aria-invalid="true" @endif>
                    {{ $option }}
                </label>
            @endforeach
        </fieldset>
    @else
        <div>
            <label for="{{ $questionId }}">{{ $label }}</label>
            @if ($question['type'] === 'textarea')
                <textarea id="{{ $questionId }}" name="{{ $name }}" aria-describedby="{{ $questionId }}-error"
                    @required($required) @if ($formErrors->has($field)) aria-invalid="true" @endif>{{ $value }}</textarea>
            @elseif ($question['type'] === 'select')
                <select id="{{ $questionId }}" name="{{ $name }}" aria-describedby="{{ $questionId }}-error"
                    @required($required) @if ($formErrors->has($field)) aria-invalid="true" @endif>
                    <option value="">{{ $t('choose') }}</option>
                    @foreach ($question['options'] ?? [] as $option)
                        <option value="{{ $option }}" @selected($value === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            @elseif ($question['type'] === 'checkbox')
                <input id="{{ $questionId }}" type="checkbox" name="{{ $name }}" value="1"
                    aria-describedby="{{ $questionId }}-error" @checked($checked) @required($required)
                    @if ($formErrors->has($field)) aria-invalid="true" @endif>
            @else
                <input id="{{ $questionId }}" type="{{ match ($question['type']) { 'email' => 'email', 'phone' => 'tel', default => 'text' } }}"
                    name="{{ $name }}" value="{{ $value }}" aria-describedby="{{ $questionId }}-error" @required($required)
                    @if ($formErrors->has($field)) aria-invalid="true" @endif>
            @endif
        </div>
    @endif
    <p id="{{ $questionId }}-error" data-field-error="{{ $field }}" role="alert"
        @if (!$formErrors->has($field)) hidden @endif>{{ $formErrors->first($field) }}</p>
@endforeach
