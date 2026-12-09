<p data-host-zone>{{ $t('timezone') }} <span>{{ $timezone }}</span></p>
<div data-guest-zone hidden>
    <label for="{{ $id }}-timezone">{{ $t('timezone_select') }}</label>
    <select id="{{ $id }}-timezone" aria-describedby="{{ $id }}-timezone-error"></select>
</div>
<input type="hidden" name="timezone" value="{{ $timezone }}">
<p id="{{ $id }}-timezone-error" data-field-error="timezone" role="alert" @if (!$formErrors->has('timezone')) hidden @endif>{{ $formErrors->first('timezone') }}</p>
