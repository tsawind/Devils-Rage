<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 7 Dec: a file a Devils app keeps on SeAT: a save file ("save", private) or a setup ("setup":
 * an overview, a client layout; private until shared). The bytes live on disk (`path()`).
 *
 * @property int $id
 * @property int $user_id
 * @property string $kind
 * @property string $name
 * @property int $bytes
 * @property int $expected
 * @property bool $shared
 * @property bool $ready
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class AppFile extends Model
{
    public const KINDS = ['save', 'setup'];

    /** Bytes one person may keep here, and one file's most. */
    public const QUOTA = 600 * 1024 * 1024;

    public const MAX_FILE = 200 * 1024 * 1024;

    /** Bytes per upload / download piece (well under PHP's usual 8 MB post limit). */
    public const CHUNK = 4 * 1024 * 1024;

    protected $table = 'devilsrage_app_files';

    protected $fillable = ['user_id', 'kind', 'name', 'bytes', 'expected', 'shared', 'ready'];

    /** @var array<string, string> */
    protected $casts = ['user_id' => 'integer', 'bytes' => 'integer', 'expected' => 'integer', 'shared' => 'boolean', 'ready' => 'boolean'];

    public function path(): string
    {
        return storage_path('app/devilsrage-app-files/'.$this->user_id.'/'.$this->id.'.bin');
    }

    /** @return array<string, mixed> */
    public function summary(int $viewer): array
    {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'name' => $this->name, 'bytes' => $this->bytes,
            'shared' => $this->shared, 'mine' => $this->user_id === $viewer,
            'at' => $this->created_at?->getTimestamp(),
        ];
    }

    /** Plain rules (tested in tests/app-files-test.php). */
    public static function nameOk(string $name): bool
    {
        return $name !== '' && mb_strlen($name) <= 120 && preg_match('/^[^\\\\\/:*?"<>|\x00-\x1f]+$/u', $name) === 1;
    }

    public static function fits(int $usedBytes, int $newBytes): bool
    {
        return $newBytes > 0 && $newBytes <= self::MAX_FILE && $usedBytes + $newBytes <= self::QUOTA;
    }
}
