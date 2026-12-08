<?php

namespace Goldnead\StatamicBooking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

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
        return static::query()->createOrFirst(['id' => 1], ['weekly' => []]);
    }

    public static function lockCurrent(): self
    {
        $query = self::query()->whereKey(1);

        // SQLite ignores FOR UPDATE, so acquire its write lock explicitly.
        if (DB::connection()->getDriverName() === 'sqlite') {
            $query->toBase()->update(['id' => DB::raw('id')]);
        }

        return $query->lockForUpdate()->firstOrFail();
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
