<?php

namespace Goldnead\StatamicBooking\Models;

use Goldnead\StatamicBooking\Models\Concerns\BelongsToHost;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property int|null $host_id
 * @property string $kind
 * @property int|null $capacity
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
 * @property string|null $mail_group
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

    /** One host, one guest per appointment. */
    public const KIND_SINGLE = 'single';

    /** One host, several guests share an appointment (a session), one seat per booking. */
    public const KIND_GROUP = 'group';

    /** Several hosts, one guest: only times when all of them are free. */
    public const KIND_COLLECTIVE = 'collective';

    public const COACHING_TRACK = 'track';

    public const COACHING_CREDIT = 'credit';

    protected $guarded = [];

    protected $attributes = [
        'kind' => self::KIND_SINGLE,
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
            'capacity' => 'integer',
            'price_cents' => 'integer',
            'coaching_session_type_id' => 'integer',
            'reminder_minutes_before' => 'integer',
            'active' => 'boolean',
            'requires_confirmation' => 'boolean',
        ];
    }

    /** The timezone the host's hours are in, which is the zone the guest page shows days in. */
    public function hostTimezone(): string
    {
        return Schedule::forHost($this->resolveHost())->timezone;
    }

    public function isGroup(): bool
    {
        return $this->kind === self::KIND_GROUP;
    }

    public function isCollective(): bool
    {
        return $this->kind === self::KIND_COLLECTIVE;
    }

    /**
     * Who takes this appointment: the host the type names, else the site's default host. For a collective type the
     * organiser, who is the first required host (lowest id) unless the type names one.
     */
    public function resolveHost(): Host
    {
        if ($this->isCollective()) {
            // A new row gets the default host in `host_id`, which need not take part: the organiser is the named host
            // only when that host is one of the participants.
            // Only a required host can organise: an optional one may be away, and the type is closed without a required host.
            $required = $this->hosts()->get()->filter(fn (Host $host) => $host->isRequired());
            $organiser = $required->firstWhere('id', $this->host_id) ?? $required->first();
            if ($organiser !== null) {
                return $organiser;
            }
        }

        return ($this->host_id === null ? null : Host::query()->find($this->host_id)) ?? Host::default();
    }

    /**
     * The hosts of a collective type (pivot `required`: a host that is not required joins when free). Empty for the other kinds.
     *
     * @return BelongsToMany<Host, $this>
     */
    public function hosts(): BelongsToMany
    {
        return $this->belongsToMany(Host::class, Booking::tableName().'_event_type_hosts', 'event_type_id', 'host_id')
            ->withPivot('required')->withTimestamps()->orderBy(Host::query()->getModel()->getTable().'.id');
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'event_type_id');
    }

    public function forDuration(mixed $duration = null): self
    {
        // Without several durations there is nothing to choose: a duration sent along anyway is ignored, as before.
        if (! $this->durations) {
            $duration = null;
        }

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
