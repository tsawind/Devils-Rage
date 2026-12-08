<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 7 Dec: a Devils app's key for SeAT (only its SHA-256 is kept).
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $key_hash
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class AppKey extends Model
{
    protected $table = 'devilsrage_app_keys';

    protected $fillable = ['user_id', 'name', 'key_hash', 'last_used_at', 'revoked_at'];

    /** @var array<string, string> */
    protected $casts = ['user_id' => 'integer', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];

    /** A new key: the plain text (shown once, to the app) and its row. */
    public static function make(int $userId, string $name): array
    {
        $plain = 'drk_'.bin2hex(random_bytes(24));
        $row = self::query()->create(['user_id' => $userId, 'name' => mb_substr($name, 0, 80), 'key_hash' => hash('sha256', $plain)]);

        return [$plain, $row];
    }

    public static function findByPlain(string $plain): ?self
    {
        if (! str_starts_with($plain, 'drk_') || strlen($plain) !== 52) {
            return null;
        }

        return self::query()->where('key_hash', hash('sha256', $plain))->whereNull('revoked_at')->first();
    }
}
