<?php

namespace Goldnead\StatamicBooking\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property string $timezone
 * @property array<string, list<array{string, string}>> $weekly
 * @property string|null $feed_token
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

    /** The stored token, or null when none is set or it no longer decrypts (APP_KEY changed): then a new one is issued. */
    public function feedTokenOrNull(): ?string
    {
        $raw = $this->getRawOriginal('feed_token');
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (DecryptException $e) {
            report($e);

            return null;
        }
    }

    public function ensureFeedToken(): string
    {
        return $this->feedTokenOrNull() ?? DB::transaction(function (): string {
            $schedule = self::lockCurrent();

            return $schedule->feedTokenOrNull() ?? $schedule->regenerateFeedToken();
        });
    }

    public function regenerateFeedToken(): string
    {
        $token = Str::random(40);
        // Written around the cast: update() would decrypt the old value to compare, which fails for a broken one.
        $this->newQuery()->whereKey($this->getKey())->update(['feed_token' => Crypt::encryptString($token), 'updated_at' => now()]);
        $this->refresh();

        return $token;
    }

    protected function casts(): array
    {
        return ['weekly' => 'array', 'feed_token' => 'encrypted'];
    }
}
