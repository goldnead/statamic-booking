<?php

namespace Goldnead\StatamicBooking\Native;

use Goldnead\StatamicBooking\Models\EventType;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class GuestValidation
{
    /**
     * @param  array<string, mixed>  $guest
     * @return array{name: string, email: string, timezone?: string|null, language?: string|null, answers?: array<string, mixed>|null}
     */
    public static function validate(EventType $type, array $guest): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'timezone' => ['nullable', 'timezone:all'],
            'language' => ['nullable', 'string', 'max:35', 'regex:/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8}){0,3}$/iD'],
            'answers' => ['nullable', 'array'],
        ];

        $questions = array_column($type->questions ?? [], null, 'handle');

        if (is_array($guest['answers'] ?? null)) {
            $guest['answers'] = array_intersect_key($guest['answers'], $questions);
        }

        $labels = [];
        $messages = [];
        foreach ($questions as $handle => $question) {
            $field = 'answers.'.str_replace('.', '\\.', $handle);
            $rules[$field] = [
                ($question['required'] ?? false) ? 'required' : 'nullable',
                ...match ($question['type']) {
                    'email' => ['string', 'email', 'max:254'],
                    'select', 'radio' => ['string', Rule::in($question['options'] ?? [])],
                    'phone' => ['string', 'max:40', 'regex:/^\+?[0-9(). -]+$/D', 'regex:/^(?:\D*\d){5,15}\D*$/D'],
                    'checkbox' => [($question['required'] ?? false) ? 'accepted' : 'boolean'],
                    'textarea' => ['string', 'max:5000'],
                    default => ['string', 'max:2000'],
                },
            ];
            $labels[$field] = $question['label'];
            // A required box is answered with a short sentence, not with its (often long) label.
            if ($question['type'] === 'checkbox') {
                $messages[$field.'.accepted'] = __('statamic-booking::native.validation_accepted');
            }

            if ($question['type'] === 'checkbox' && (is_array($guest['answers'] ?? null) || ! isset($guest['answers']))) {
                $guest['answers'][$handle] = match ($guest['answers'][$handle] ?? null) {
                    'yes', 'on', 'true', '1', 1 => true,
                    '0', 0, null => false,
                    default => $guest['answers'][$handle],
                };
            }
        }

        return Validator::make($guest, $rules, $messages, $labels)->validate();
    }
}
