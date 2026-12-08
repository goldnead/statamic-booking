<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('statamic-booking::native.manage') }}</title>
    <style>
        body { font: 1rem/1.5 system-ui, sans-serif; max-width: 40rem; margin: 3rem auto; padding: 0 1rem; }
    </style>
</head>
<body>
<main>
    <p role="status">{{ __('statamic-booking::native.picker_check_email') }}</p>
</main>
</body>
</html>
