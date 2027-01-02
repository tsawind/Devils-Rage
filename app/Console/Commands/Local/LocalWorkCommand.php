<?php

declare(strict_types=1);

namespace App\Console\Commands\Local;

use App\Console\Commands\CheckConnectionAgeCommand;
use App\Console\Commands\GetServerStatusCommand;
use App\Console\Commands\Signatures\DeleteOldSignaturesCommand;
use App\Console\Commands\Signatures\ReleaseExpiredArmsCommand;
use App\Console\Commands\Sovereignty\GetSovereigntiesCommand;
use App\Console\Commands\TidyIntelCommand;
use App\Support\AppPresence;
use App\Support\LocalMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * 1 Jan 2027: what the server's scheduler does, for the mapper on a PC: one process that wakes up
 * every few seconds, instead of a new one for every task.
 */
final class LocalWorkCommand extends Command
{
    protected $signature = 'local:work {--once : Every task once, then stop}';

    protected $description = 'The timed work of the mapper on a PC';

    /** Every how many seconds. */
    private const array TASKS = [
        ReleaseExpiredArmsCommand::class => 60,
        GetServerStatusCommand::class => 120,
        CheckConnectionAgeCommand::class => 600,
        DeleteOldSignaturesCommand::class => 600,
        TidyIntelCommand::class => 600,
        GetSovereigntiesCommand::class => 86_400,
    ];

    public function handle(): int
    {
        if (! LocalMapper::on()) {
            $this->error('Only for the mapper on a PC (LOCAL_MAPPER).');

            return self::FAILURE;
        }
        /** @var array<class-string, int> $last */
        $last = [];
        do {
            $now = now()->getTimestamp();
            $this->try('presence', AppPresence::expire(...));
            foreach (self::TASKS as $task => $every) {
                if ($now - ($last[$task] ?? 0) >= $every) {
                    $last[$task] = $now;
                    $this->try($task, fn () => Artisan::call($task));
                }
            }
            if ($this->option('once')) {
                break;
            }
            Sleep::for(5)->seconds();
        } while (true);

        return self::SUCCESS;
    }

    /** One that fails (no internet, a busy file) never stops the others. */
    private function try(string $what, callable $do): void
    {
        try {
            $do();
        } catch (Throwable $problem) {
            Log::warning(sprintf('local work: %s: %s', class_basename($what), $problem->getMessage()));
        }
    }
}
