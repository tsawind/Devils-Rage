<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Events\MapSolarsystems\IntelChangedEvent;
use App\Models\Alliance;
use App\Models\Corporation;
use App\Models\IntelEntry;
use App\Models\IntelStructure;
use App\Models\Killmail;
use App\Support\StructureScan;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * 28 Dec: keeps the maps' structure intel true by itself: a structure whose killmail came in is
 * marked gone, and D-scans the app sent are dropped after two weeks (pasted ones stay).
 */
final class TidyIntelCommand extends AppCommand
{
    private const int KILL_DAYS = 3;

    private const int SCAN_DAYS = 14;

    /**
     * @var string
     */
    protected $signature = 'app:tidy-intel';

    /**
     * @var string
     */
    protected $description = 'Mark structures that were killed as gone, and drop old D-scans sent by the app';

    public function handle(): int
    {
        $gone = $this->markKilled();
        $dropped = IntelEntry::query()
            ->where('kind', 'dscan')
            ->whereNotNull('data->pilot')
            ->where('created_at', '<', now()->subDays(self::SCAN_DAYS))
            ->delete();
        // 31 Dec: who was in Local two weeks ago helps nobody.
        IntelEntry::query()->where('kind', 'local')->where('created_at', '<', now()->subDays(self::SCAN_DAYS))->delete();

        $this->info(sprintf('Structures gone: %d, old D-scans dropped: %d', $gone, $dropped));

        return Command::SUCCESS;
    }

    private function markKilled(): int
    {
        /** @var Collection<int, Collection<int, IntelStructure>> $bySystem */
        $bySystem = IntelStructure::query()->where('state', '!=', 'gone')->get()->groupBy('solarsystem_id');
        if ($bySystem->isEmpty()) {
            return 0;
        }
        $kills = Killmail::query()
            ->whereIn('solarsystem_id', $bySystem->keys()->all())
            ->where('time', '>=', now()->subDays(self::KILL_DAYS))
            ->whereIn('data->victim->ship_type_id', StructureScan::typeIds())
            ->orderBy('time')
            ->get(['id', 'solarsystem_id', 'time', 'data']);

        $gone = 0;
        foreach ($kills as $kill) {
            $kind = StructureScan::kindOfTypeId((int) data_get($kill->data, 'victim.ship_type_id'));
            $time = CarbonImmutable::parse((string) $kill->time);
            $owners = $this->ownersOf((int) data_get($kill->data, 'victim.corporation_id'), (int) data_get($kill->data, 'victim.alliance_id'));
            // Seen after the kill: that one is alive.
            $candidates = $bySystem->get($kill->solarsystem_id, collect())
                ->filter(fn (IntelStructure $structure): bool => $structure->kind === $kind && $structure->state !== 'gone' && $structure->seen_at->lt($time));
            foreach ($candidates->groupBy('map_id') as $onMap) {
                $owned = $onMap->filter(fn (IntelStructure $structure): bool => in_array(mb_strtolower((string) $structure->owner), $owners, true));
                $pick = $owned->isNotEmpty() ? $owned : $onMap->filter(fn (IntelStructure $structure): bool => $structure->owner === null);
                // Two alike: the killmail doesn't say which, so a pilot has to.
                if ($pick->count() !== 1) {
                    continue;
                }
                $this->markGone($pick->first(), $time);
                $gone++;
            }
        }

        return $gone;
    }

    private function markGone(IntelStructure $structure, CarbonImmutable $time): void
    {
        $structure->fill(['state' => 'gone', 'timer_at' => null, 'seen_at' => $time, 'updated_by_name' => 'Killmail'])->save();
        IntelEntry::query()->create([
            'map_id' => $structure->map_id,
            'solarsystem_id' => $structure->solarsystem_id,
            'intel_structure_id' => $structure->id,
            'kind' => 'structure',
            'body' => sprintf('%s%s: destroyed (killmail of %s EVE)', ucfirst($structure->kind), $structure->name ? ' "'.$structure->name.'"' : '', $time->format('M j H:i')),
            'data' => ['action' => 'updated', 'state' => 'gone'],
            'author_name' => 'Killmail',
        ]);
        IntelChangedEvent::dispatch($structure->map_id);
    }

    /**
     * @return list<string>
     */
    private function ownersOf(int $corporationId, int $allianceId): array
    {
        $names = [];
        foreach ([Corporation::query()->find($corporationId, ['id', 'name', 'ticker']), Alliance::query()->find($allianceId, ['id', 'name', 'ticker'])] as $organisation) {
            if ($organisation !== null) {
                $names[] = mb_strtolower((string) $organisation->name);
                $names[] = mb_strtolower((string) $organisation->ticker);
            }
        }

        return array_values(array_filter($names, fn (string $name): bool => $name !== ''));
    }
}
