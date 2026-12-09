<p data-host-zone>{{ $t('timezone') }} <span>{{ $timezone }}</span></p>
{{-- Closed by default: a quiet line "Time zone Europe/Berlin · change" that opens the select (the script fills in the zone). --}}
<details data-guest-zone hidden>
    <summary>{{ $t('timezone') }} <span data-zone-name></span> · <u>{{ $t('timezone_change') }}</u></summary>
    <label for="{{ $id }}-timezone">{{ $t('timezone_select') }}</label>
    <select id="{{ $id }}-timezone" aria-describedby="{{ $id }}-timezone-error"></select>
</details>
<input type="hidden" name="timezone" value="{{ $timezone }}">
<p id="{{ $id }}-timezone-error" data-field-error="timezone" role="alert" @if (!$formErrors->has('timezone')) hidden @endif>{{ $formErrors->first('timezone') }}</p>
