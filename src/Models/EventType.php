<?php

namespace Goldnead\StatamicBooking\Models;

use Goldnead\StatamicBooking\Models\Concerns\BelongsToHost;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property int|null $host_id
 * @property int $duration_minutes
 * @property int $buffer_before_minutes
 * @property int $buffer_after_minutes
 * @property int $min_notice_minutes
 * @property int $max_days_ahead
 * @property int|null $slot_interval_minutes
 * @property int|null $daily_limit
 * @property bool $active
 * @property string $handle
 * @property string $title
 * @property string|null $description
 * @property string $location_type
 * @property string|null $location_value
 * @property string|null $conference_provider
 * @property string|null $language
 * @property int|null $price_cents
 * @property string $currency
 * @property int|null $reminder_minutes_before
 * @property int $cancel_cutoff_hours
 * @property int|null $coaching_session_type_id
 * @property string|null $coaching_mode
 * @property bool $requires_confirmation
 * @property list<array{minutes: int, price_cents: int|null, label: string|null}>|null $durations
 * @property string|null $redirect_url
 * @property list<array{handle: string, label: string, type: string, required?: bool, options?: list<string>}>|null $questions
 */
class EventType extends Model
{
    use BelongsToHost;

    public const COACHING_TRACK = 'track';

    public const COACHING_CREDIT = 'credit';

    protected $guarded = [];

    protected $attributes = [
        'buffer_before_minutes' => 0,
        'buffer_after_minutes' => 0,
        'min_notice_minutes' => 0,
        'max_days_ahead' => 60,
        'requires_confirmation' => false,
        'location_type' => 'link',
        'currency' => 'EUR',
        'cancel_cutoff_hours' => 24,
        'active' => true,
    ];

    public function getTable(): string
    {
        return Booking::tableName().'_event_types';
    }

    protected function casts(): array
    {
        return [
            'questions' => 'array',
            'durations' => 'array',
            'duration_minutes' => 'integer',
            'price_cents' => 'integer',
            'coaching_session_type_id' => 'integer',
            'reminder_minutes_before' => 'integer',
            'active' => 'boolean',
            'requires_confirmation' => 'boolean',
        ];
    }

    /** Who takes this appointment: the host the type names, else the site's default host. */
    public function resolveHost(): Host
    {
        return ($this->host_id === null ? null : Host::query()->find($this->host_id)) ?? Host::default();
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'event_type_id');
    }

    public function forDuration(mixed $duration = null): self
    {
        $options = $this->durations ?: [
            ['minutes' => $this->duration_minutes, 'price_cents' => $this->price_cents, 'label' => null],
        ];

        $validList = ! $this->durations
            || ($this->coaching_session_type_id === null && count($options) >= 2 && count($options) <= 6);
        $paid = $this->price_cents !== null;
        $matchingPrices = count(array_filter($options, fn (array $option) => ($option['price_cents'] !== null) === $paid));
        if ($validList && $matchingPrices === count($options)) {
            foreach ($options as $option) {
                if ($duration === null || $duration === $option['minutes'] || $duration === (string) $option['minutes']) {
                    $type = clone $this;
                    $type->slot_interval_minutes ??= $options[0]['minutes'];
                    $type->duration_minutes = $option['minutes'];
                    $type->price_cents = $option['price_cents'];

                    return $type;
                }
            }
        }

        throw ValidationException::withMessages(['duration' => __('statamic-booking::native.picker_invalid_duration')]);
    }
}
