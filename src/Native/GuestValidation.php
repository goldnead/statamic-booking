<?php

namespace Goldnead\StatamicBooking\Native;

use Goldnead\StatamicBooking\Models\EventType;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class GuestValidation
{
    /**
     * @param  array<string, mixed>  $guest
     * @return array{name: string, email: string, timezone?: string|null, answers?: array<string, mixed>|null}
     */
    public static function validate(EventType $type, array $guest): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'timezone' => ['nullable', 'timezone:all'],
            'answers' => ['nullable', 'array'],
        ];

        $questions = array_column($type->questions ?? [], null, 'handle');

        if (is_array($guest['answers'] ?? null)) {
            $guest['answers'] = array_intersect_key($guest['answers'], $questions);
        }

        $labels = [];
        foreach ($questions as $handle => $question) {
            $field = 'answers.'.str_replace('.', '\\.', $handle);
            $rules[$field] = [
                ($question['required'] ?? false) ? 'required' : 'nullable',
                ...match ($question['type']) {
                    'email' => ['string', 'email', 'max:254'],
                    'select' => ['string', Rule::in($question['options'] ?? [])],
                    'checkbox' => [($question['required'] ?? false) ? 'accepted' : 'boolean'],
                    'textarea' => ['string', 'max:5000'],
                    default => ['string', 'max:2000'],
                },
            ];
            $labels[$field] = $question['label'];

            if ($question['type'] === 'checkbox' && is_array($guest['answers'] ?? null)) {
                $value = $guest['answers'][$handle] ?? null;
                if (in_array($value, ['yes', 'on', 'true'], true)) {
                    $guest['answers'][$handle] = true;
                }
            }
        }

        return Validator::make($guest, $rules, [], $labels)->validate();
    }
}
