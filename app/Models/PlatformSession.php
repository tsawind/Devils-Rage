<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 24 Dec: a stretch of time a user had the map open on one platform ("app" or "browser").
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $name the character (and SeAT main) at the time
 * @property string $platform
 * @property string|null $app_version
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable $last_seen_at
 * @property-read User $user
 */
final class PlatformSession extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['user_id', 'name', 'platform', 'app_version', 'started_at', 'last_seen_at'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
        ];
    }
}
