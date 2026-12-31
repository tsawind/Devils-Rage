<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Alliance;
use App\Models\Character;
use App\Models\Corporation;
use App\Models\IntelEntry;
use App\Models\IntelGroupMember;
use App\Models\IntelStructure;
use App\Models\Map;
use App\Models\MapSolarsystem;
use App\Models\PilotShip;
use App\Models\Solarsystem;
use App\Models\Type;
use App\Services\NameResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use NicolasKion\Esi\Esi;

/**
 * 31 Dec: a pasted Local member list: who they are (EVE's public lookup), counted by alliance or
 * corporation, what each was last seen flying (the kills the mapper gets), and whether they have a
 * structure on this map or fought in one of its systems. Our own pilots are only counted.
 */
final readonly class LocalScan
{
    public const int MAX_NAMES = 500;

    /** Older than this, a list is no "last time" to compare with. */
    private const int COMPARE_MINUTES = 120;

    private const int SHIPS_PER_PILOT = 4;

    /** What a ship's group means to somebody deciding whether to undock. */
    private const array ROLES = [
        30 => 'capital', 485 => 'capital', 547 => 'capital', 659 => 'capital', 883 => 'capital', 1538 => 'capital', 4594 => 'capital',
        898 => 'black ops',
        541 => 'tackle', 894 => 'tackle', 831 => 'tackle',
        830 => 'cloaky', 833 => 'cloaky', 834 => 'cloaky', 963 => 'cloaky',
        832 => 'logi', 1527 => 'logi',
    ];

    public function __construct(private Esi $esi, private NameResolver $names) {}

    /**
     * The names in the copied text, or null when it isn't a member list (every line must be one name).
     *
     * @return list<string>|null
     */
    public static function names(string $text): ?array
    {
        $names = [];
        foreach (preg_split('~\R~', $text) ?: [] as $line) {
            $name = mb_trim($line);
            if ($name === '') {
                continue;
            }
            if (preg_match("~^[\p{L}\p{N}][\p{L}\p{N}' .\-]{2,36}$~u", $name) !== 1) {
                return null;
            }
            $names[mb_strtolower($name)] = $name;
        }

        return $names === [] || count($names) > self::MAX_NAMES ? null : array_values($names);
    }

    /**
     * @param  list<string>  $names
     * @return array<string, mixed>|null null when EVE knows none of them
     */
    public function read(Map $map, array $names, ?IntelEntry $previous = null, ?string $pilot = null): ?array
    {
        [$ids, $unknown] = $this->identify($names);
        if ($ids === []) {
            return null;
        }
        $affiliations = $this->affiliations(array_keys($ids));
        [$ourCorporations, $ourAlliances] = SystemIntelligence::friendlies($map);
        $ours = Character::query()->whereKey(array_keys($ids))->whereNotNull('user_id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->flip();

        $strangers = [];
        $friends = 0;
        foreach ($ids as $id => $name) {
            [$corporation, $alliance] = $affiliations[$id] ?? [0, null];
            if ($ours->has($id) || in_array($corporation, $ourCorporations, true) || ($alliance !== null && in_array($alliance, $ourAlliances, true))) {
                $friends++;

                continue;
            }
            $strangers[$id] = ['name' => $name, 'corporation_id' => $corporation, 'alliance_id' => $alliance];
        }

        $organisations = $this->organisations($strangers);
        $flown = $this->flown($map, array_keys($strangers));
        $structures = $this->structures($map);
        $farms = IntelGroupMember::groupsFor($map->id);

        $pilots = [];
        foreach ($strangers as $id => $who) {
            $pilots[] = [
                'id' => $id,
                'name' => $who['name'],
                'corporation_id' => $who['corporation_id'],
                'corporation' => $organisations['corporation:'.$who['corporation_id']]['name'] ?? null,
                'alliance_id' => $who['alliance_id'],
                'ships' => $flown[$id]['ships'] ?? [],
                'roles' => $flown[$id]['roles'] ?? [],
                'last_at' => $flown[$id]['last_at'] ?? null,
                'here' => $flown[$id]['here'] ?? null,
            ];
        }

        return [
            'pilot' => $pilot,
            'total' => count($ids),
            'ours' => $friends,
            'unknown' => $unknown,
            'pilots' => $pilots,
            'groups' => $this->groups($pilots, $organisations, $structures, $farms),
            'change' => $this->change($strangers, $previous),
        ];
    }

    /**
     * @param  list<string>  $names
     * @return array{0: array<int, string>, 1: list<string>}
     */
    private function identify(array $names): array
    {
        $found = [];
        foreach (Character::query()->whereIn('name', $names)->get(['id', 'name']) as $character) {
            $found[mb_strtolower((string) $character->name)] = [(int) $character->id, (string) $character->name];
        }
        $missing = array_values(array_filter($names, fn (string $name): bool => ! isset($found[mb_strtolower($name)])));
        if ($missing !== []) {
            $answer = $this->esi->getIds($missing);
            foreach ($answer->wasSuccessful() ? $answer->data->characters : [] as $character) {
                $found[mb_strtolower($character->name)] = [$character->id, $character->name];
            }
        }
        $ids = [];
        $unknown = [];
        foreach ($names as $name) {
            $match = $found[mb_strtolower($name)] ?? null;
            if ($match === null) {
                $unknown[] = $name;
            } else {
                $ids[$match[0]] = $match[1];
            }
        }

        return [$ids, $unknown];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{0: int, 1: int|null}> corporation and alliance
     */
    private function affiliations(array $ids): array
    {
        $answer = $this->esi->getAffiliations($ids);
        $affiliations = [];
        foreach ($answer->wasSuccessful() ? $answer->data : [] as $affiliation) {
            $affiliations[$affiliation->character_id] = [$affiliation->corporation_id, $affiliation->alliance_id ?: null];
        }

        return $affiliations;
    }

    /**
     * @param  array<int, array{name: string, corporation_id: int, alliance_id: int|null}>  $strangers
     * @return array<string, array{name: string, ticker: string|null}>
     */
    private function organisations(array $strangers): array
    {
        $corporations = array_values(array_unique(array_filter(array_column($strangers, 'corporation_id'))));
        $alliances = array_values(array_unique(array_filter(array_column($strangers, 'alliance_id'))));
        $known = [];
        foreach (Corporation::query()->whereKey($corporations)->whereNotNull('name')->get(['id', 'name', 'ticker']) as $corporation) {
            $known['corporation:'.$corporation->id] = ['name' => (string) $corporation->name, 'ticker' => $corporation->ticker ?? null];
        }
        foreach (Alliance::query()->whereKey($alliances)->whereNotNull('name')->get(['id', 'name', 'ticker']) as $alliance) {
            $known['alliance:'.$alliance->id] = ['name' => (string) $alliance->name, 'ticker' => $alliance->ticker ?? null];
        }
        $missing = [];
        foreach (['corporation' => $corporations, 'alliance' => $alliances] as $type => $ids) {
            foreach ($ids as $id) {
                if (! isset($known[$type.':'.$id])) {
                    $missing[$id] = $type;
                }
            }
        }
        foreach ($missing === [] ? [] : $this->names->resolve(array_keys($missing)) as $id => $name) {
            $known[$missing[$id].':'.$id] = ['name' => $name, 'ticker' => null];
        }

        return $known;
    }

    /**
     * What each pilot was last seen flying, newest first, and the system of this map it fought in.
     *
     * @param  list<int>  $ids
     * @return array<int, array{ships: list<array{type_id: int, name: string, group: string, count: int, last_at: string}>, roles: list<string>, last_at: string, here: string|null}>
     */
    private function flown(Map $map, array $ids): array
    {
        $rows = PilotShip::query()->whereIn('character_id', $ids)->where('last_at', '>=', now()->subDays(PilotShip::KEEP_DAYS))->orderByDesc('last_at')->get();
        $types = Type::query()->whereKey($rows->pluck('ship_type_id')->unique()->all())->with('group:id,name,category_id')->get(['id', 'name', 'group_id'])->keyBy('id');
        $onMap = MapSolarsystem::query()->where('map_id', $map->id)->whereIn('solarsystem_id', $rows->pluck('last_solarsystem_id')->unique()->all())->get(['solarsystem_id', 'alias'])->keyBy('solarsystem_id');
        $systemNames = Solarsystem::query()->whereKey($onMap->keys()->all())->pluck('name', 'id');

        $flown = [];
        foreach ($rows->groupBy('character_id') as $id => $own) {
            /** @var Collection<int, PilotShip> $own */
            $ships = [];
            $roles = [];
            foreach ($own as $row) {
                $type = $types->get($row->ship_type_id);
                // Structures shoot too: only ships.
                if ($type === null || (int) $type->group->category_id !== 6) {
                    continue;
                }
                $role = self::ROLES[(int) $type->group_id] ?? null;
                if ($role !== null) {
                    $roles[$role] = true;
                }
                $ships[] = ['type_id' => $type->id, 'name' => $type->name, 'group' => (string) $type->group->name, 'count' => $row->kills + $row->losses, 'last_at' => $row->last_at->toIso8601String()];
            }
            $first = $own->first();
            $here = $own->first(fn (PilotShip $row): bool => $onMap->has($row->last_solarsystem_id));
            $flown[(int) $id] = [
                'ships' => array_slice($ships, 0, self::SHIPS_PER_PILOT),
                'roles' => array_keys($roles),
                'last_at' => $first->last_at->toIso8601String(),
                'here' => $here instanceof PilotShip ? ((string) $onMap->get($here->last_solarsystem_id)?->alias ?: (string) $systemNames->get($here->last_solarsystem_id)) : null,
            ];
        }

        return $flown;
    }

    /**
     * Structures standing in this map's systems, by the owner written on them.
     *
     * @return array<string, list<string>>
     */
    private function structures(Map $map): array
    {
        $systems = MapSolarsystem::query()->where('map_id', $map->id)->with('solarsystem:id,name')->get()->keyBy('solarsystem_id');
        $owned = [];
        $structures = IntelStructure::query()
            ->where('map_id', $map->id)
            ->whereIn('solarsystem_id', $systems->keys()->all())
            ->whereNotNull('owner')
            ->whereNotIn('state', ['gone', 'abandoned'])
            ->get(['solarsystem_id', 'kind', 'owner']);
        foreach ($structures as $structure) {
            $system = $systems->get($structure->solarsystem_id);
            $label = ($structure->kind === 'pos' ? 'POS' : ucfirst($structure->kind)).' in '.((string) $system?->alias ?: (string) $system?->solarsystem->name);
            $owned[mb_strtolower(mb_trim((string) $structure->owner))][] = $label;
        }

        return $owned;
    }

    /**
     * @param  list<array<string, mixed>>  $pilots
     * @param  array<string, array{name: string, ticker: string|null}>  $organisations
     * @param  array<string, list<string>>  $structures
     * @param  array<string, string>  $farms
     * @return list<array<string, mixed>>
     */
    private function groups(array $pilots, array $organisations, array $structures, array $farms): array
    {
        $groups = [];
        foreach ($pilots as $pilot) {
            $type = $pilot['alliance_id'] === null ? 'corporation' : 'alliance';
            $id = $pilot['alliance_id'] ?? $pilot['corporation_id'];
            $key = $type.':'.$id;
            $groups[$key] ??= ['type' => $type, 'id' => $id, 'name' => $organisations[$key]['name'] ?? 'Unknown', 'count' => 0, 'farm' => null, 'structures' => [], 'roles' => []];
            $groups[$key]['count']++;
            foreach ($pilot['roles'] as $role) {
                $groups[$key]['roles'][$role] = ($groups[$key]['roles'][$role] ?? 0) + 1;
            }
            foreach (array_unique([$key, 'corporation:'.$pilot['corporation_id']]) as $owner) {
                $organisation = $organisations[$owner] ?? null;
                foreach (array_filter([$organisation['name'] ?? null, $organisation['ticker'] ?? null]) as $name) {
                    $lower = mb_strtolower($name);
                    $groups[$key]['farm'] ??= $farms[$lower] ?? null;
                    $groups[$key]['structures'] = array_values(array_unique([...$groups[$key]['structures'], ...($structures[$lower] ?? [])]));
                }
            }
        }
        usort($groups, fn (array $a, array $b): int => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return array_map(fn (array $group): array => [...$group, 'roles' => (object) $group['roles']], $groups);
    }

    /**
     * @param  array<int, array{name: string, corporation_id: int, alliance_id: int|null}>  $strangers
     * @return array{since: string, came: list<string>, went: list<string>}|null
     */
    private function change(array $strangers, ?IntelEntry $previous): ?array
    {
        if (! $previous instanceof IntelEntry || ! is_array($previous->data['pilots'] ?? null)) {
            return null;
        }
        $seen = CarbonImmutable::instance($previous->created_at);
        if ($seen->lt(CarbonImmutable::now()->subMinutes(self::COMPARE_MINUTES))) {
            return null;
        }
        $before = array_column($previous->data['pilots'], 'name', 'id');

        return [
            'since' => $seen->toIso8601String(),
            'came' => array_values(array_map(fn (array $who): string => $who['name'], array_diff_key($strangers, $before))),
            'went' => array_values(array_diff_key($before, $strangers)),
        ];
    }
}
