<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Statamic\Facades\Blueprint;
use Statamic\Fields\Blueprint as StatamicBlueprint;

final class SetupBlueprint
{
    /** @param array<string, mixed> $config */
    public static function field(string $handle, string $type, array $config = []): array
    {
        return ['handle' => $handle, 'field' => [
            'display' => __("statamic-booking::cp.$handle"),
            'type' => $type,
        ] + $config];
    }

    /** @param list<string> $options */
    public static function options(array $options): array
    {
        return array_combine($options, array_map(fn ($option) => __("statamic-booking::cp.option_$option"), $options));
    }

    /** @param array<string, list<array<string, mixed>>> $sections */
    public static function make(array $sections): StatamicBlueprint
    {
        return Blueprint::make()->setContents(['tabs' => ['main' => [
            'sections' => collect($sections)->map(fn ($fields, $section) => [
                'display' => __("statamic-booking::cp.$section"),
                'fields' => $fields,
            ])->values()->all(),
        ]]]);
    }
}
