<?php

declare(strict_types=1);

namespace App\Console\Commands\Killmails;

use App\Console\Commands\AppCommand;
use App\Models\Killmail;
use App\Models\PilotShip;
use App\Support\PilotShips;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * 31 Dec: counts the kills kept from before the Local scanner into `pilot_ships`, a little at a
 * time, newest first; the listener counts the new ones itself. Also forgets what's too old.
 */
final class FillPilotShipsCommand extends AppCommand
{
    private const string STATE = 'dr:pilot-ships-fill';

    private const int PER_ROUND = 500;

    private const int SECONDS = 40;

    /**
     * @var string
     */
    protected $signature = 'app:fill-pilot-ships';

    /**
     * @var string
     */
    protected $description = 'Count the kept killmails into what each pilot flies';

    public function handle(): int
    {
        PilotShip::query()->where('last_at', '<', now()->subDays(PilotShip::KEEP_DAYS))->delete();

        /** @var array{before: string, next: int|null, done: bool}|null $state */
        $state = Cache::get(self::STATE);
        if ($state === null) {
            // First time, or the note of how far it got is lost: from the start, so nothing counts twice.
            PilotShip::query()->truncate();
            $state = ['before' => now()->toIso8601String(), 'next' => null, 'done' => false];
        }
        if ($state['done']) {
            return self::SUCCESS;
        }
        Cache::forever(self::STATE, $state);

        $until = microtime(true) + self::SECONDS;
        do {
            $killmails = Killmail::query()
                ->when($state['next'] !== null, fn ($query) => $query->where('id', '<', $state['next']))
                ->orderByDesc('id')
                ->limit(self::PER_ROUND)
                ->get(['id', 'solarsystem_id', 'time', 'data', 'created_at']);
            if ($killmails->isEmpty()) {
                $state['done'] = true;
                Cache::forever(self::STATE, $state);
                $this->info('Every kept kill is counted.');

                return self::SUCCESS;
            }
            $before = CarbonImmutable::parse($state['before']);
            PilotShips::countAll($killmails->filter(fn (Killmail $killmail): bool => CarbonImmutable::parse($killmail->created_at)->lt($before)));
            $state['next'] = (int) $killmails->last()->id;
            Cache::forever(self::STATE, $state);
        } while (microtime(true) < $until);

        return self::SUCCESS;
    }
}
