<?php

namespace Goldnead\StatamicBooking\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $timezone
 * @property array<string, list<array{string, string}>> $weekly
 */
class Schedule extends Model
{
    protected $guarded = [];

    protected $attributes = ['timezone' => 'Europe/Berlin'];

    public static function current(): self
    {
        return static::query()->firstOrCreate(['id' => 1], ['weekly' => []]);
    }

    public function getTable(): string
    {
        return Booking::tableName().'_schedule';
    }

    protected function casts(): array
    {
        return ['weekly' => 'array'];
    }
}
