<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Services;

use CryptaTech\Seat\Fitting\Models\Fitting;
use DevilsRage\Seat\Fits\EsiFitConverter;
use DevilsRage\Seat\Models\Account;
use DevilsRage\Seat\Skills\FleetMatch;
use DevilsRage\Seat\Skills\FleetShips;
use DevilsRage\Seat\Skills\SkillCheck;
use DevilsRage\Seat\Skills\SkillMath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Seat\Eveapi\Models\Assets\CharacterAsset;
use Seat\Eveapi\Models\Character\CharacterInfo;
use Seat\Eveapi\Models\Character\CharacterSkill;
use Seat\Eveapi\Models\Clones\CharacterImplant;
use Seat\Web\Models\User;

/**
 * 30 / 31 Dec: a fleet against people's accounts: who flies what with the least left to train (one
 * character per account), and what each still needs. The Fleet planner asks it for several fleets.
 */
final class FleetReadiness
{
    /** @var array<string, array{groups: array<string, list<int>>, labels: array<string, array{name: string, owner: string, omega: bool|null}>, known: list<int>, total_sp: array<int, int>, unknown: int}> */
    private array $crews = [];

    /** @var array<int, array{fit: Fitting, required: array<int, int>, modules: array<int, int>, hull: int}|null> */
    private array $fits = [];

    /** @var array<string, array<int, array{missing: array<int, int>, missing_points: int, seconds: int, done_points: int, total_points: int}>> */
    private array $status = [];

    public function __construct(private readonly SkillCheck $skills, private readonly OmegaStatus $omega) {}

    /**
     * Every account of these people, and each character that isn't in one: one pilot at a time each.
     *
     * @param  list<int>  $userIds
     * @param  array<int, string>  $members  user id => name
     * @return array{groups: array<string, list<int>>, labels: array<string, array{name: string, owner: string, omega: bool|null}>, known: list<int>, total_sp: array<int, int>, unknown: int}
     */
    public function crew(array $userIds, array $members, bool $onlyOmega): array
    {
        sort($userIds);
        $cacheKey = implode(',', $userIds).($onlyOmega ? '+o' : '');
        if (isset($this->crews[$cacheKey])) {
            return $this->crews[$cacheKey];
        }

        $accounts = Account::query()->whereIn('user_id', $userIds)->with('characters')->ordered()->get();
        $omegaStatus = $this->omega->forAccounts($accounts);
        $groups = [];
        $labels = [];
        $taken = [];
        foreach ($accounts as $account) {
            $ids = $account->characters->pluck('character_id')->map(fn ($id): int => (int) $id)->all();
            if ($ids === []) {
                continue;
            }
            $key = 'a'.$account->id;
            $groups[$key] = $ids;
            $taken = [...$taken, ...$ids];
            $state = $omegaStatus[$account->id]['state'] ?? null;
            $labels[$key] = ['name' => (string) $account->nickname, 'owner' => (string) ($members[(int) $account->user_id] ?? ''), 'omega' => in_array($state, ['ok', 'soon', 'auto'], true)];
        }
        foreach (User::query()->whereIn('id', $userIds)->get() as $user) {
            foreach (array_diff(array_map('intval', $user->associatedCharacterIds()), $taken) as $id) {
                $groups['c'.$id] = [$id];
                $labels['c'.$id] = ['name' => 'not in an account', 'owner' => (string) ($members[(int) $user->id] ?? ''), 'omega' => null];
            }
        }
        if ($onlyOmega) {
            $groups = array_filter($groups, fn (string $key): bool => $labels[$key]['omega'] === true, ARRAY_FILTER_USE_KEY);
        }
        $characterIds = array_values(array_unique(array_merge([], ...array_values($groups))));
        // SeAT has to know a character's skills to say anything about it.
        $totalSp = CharacterSkill::query()->whereIn('character_id', $characterIds)->groupBy('character_id')
            ->selectRaw('character_id, SUM(skillpoints_in_skill) as total')->pluck('total', 'character_id')->map(fn ($total): int => (int) $total)->all();
        $known = array_values(array_filter($characterIds, fn (int $id): bool => isset($totalSp[$id])));

        return $this->crews[$cacheKey] = ['groups' => $groups, 'labels' => $labels, 'known' => $known, 'total_sp' => $totalSp, 'unknown' => count($characterIds) - count($known)];
    }

    /**
     * Who sits where, and what each still has to train.
     *
     * @param  list<array{fit: int, hull: string|null, count: int}>  $ships
     * @param  array{groups: array<string, list<int>>, labels: array<string, array{name: string, owner: string, omega: bool|null}>, known: list<int>, total_sp: array<int, int>, unknown: int}  $crew
     * @return array{seats: list<array{fit: int, account: string|null, character_id: int|null, missing: array<int, int>, missing_points: int, seconds: int}>, lines: list<array{fit: int, fit_name: string|null, hull: string, hull_id: int|null, count: int, ready: int, soon: int, people: array<string, array{ready: int, soon: int, later: int}>}>, ready: int, soon: int, empty: int, unpicked: int}
     */
    public function match(array $ships, array $crew): array
    {
        $this->loadFits(array_column($ships, 'fit'));
        $wanted = [];
        $missing = [];
        $lines = [];
        $unpicked = 0;
        foreach ($ships as $line) {
            $fit = $line['fit'] > 0 ? ($this->fits[$line['fit']] ?? null) : null;
            if ($fit === null) {
                // No fit picked (or it was deleted on SeAT): nothing can be said about it.
                $unpicked += $line['count'];
                $lines[] = ['fit' => 0, 'fit_name' => null, 'hull' => (string) ($line['hull'] ?? 'A deleted fit'), 'hull_id' => null, 'count' => $line['count'], 'ready' => 0, 'soon' => 0, 'people' => []];

                continue;
            }
            $key = 'f'.$line['fit'];
            $status = $this->status($line['fit'], $crew['known']);
            $missing[$key] = array_map(fn (array $row): float => (float) $row['missing_points'], $status);
            array_push($wanted, ...array_fill(0, $line['count'], $key));
            $people = FleetShips::byPerson($crew['groups'], array_map(fn (array $label): string => $label['owner'], $crew['labels']), array_map(fn (array $row): int => $row['missing'] === [] ? 0 : max(1, $row['seconds']), $status), SkillCheck::CLOSE_SECONDS);
            $lines[] = [
                'fit' => $line['fit'], 'fit_name' => (string) $fit['fit']->name, 'hull' => (string) ($fit['fit']->ship->typeName ?? ''), 'hull_id' => $fit['hull'], 'count' => $line['count'],
                'ready' => array_sum(array_column($people, 'ready')), 'soon' => array_sum(array_column($people, 'soon')), 'people' => $people,
            ];
        }

        $seats = [];
        $ready = $soon = $empty = 0;
        foreach (FleetMatch::assign($wanted, $crew['groups'], $missing) as $seat) {
            $fitId = (int) substr($seat['seat'], 1);
            $need = $seat['character_id'] === null ? null : $this->status($fitId, $crew['known'])[$seat['character_id']];
            if ($need === null) {
                $empty++;
            } elseif ($need['missing'] === []) {
                $ready++;
            } elseif ($need['seconds'] <= SkillCheck::CLOSE_SECONDS) {
                $soon++;
            }
            $seats[] = ['fit' => $fitId, 'account' => $seat['account'], 'character_id' => $seat['character_id'], 'missing' => $need['missing'] ?? [], 'missing_points' => $need['missing_points'] ?? 0, 'seconds' => $need['seconds'] ?? 0];
        }

        return ['seats' => $seats, 'lines' => $lines, 'ready' => $ready, 'soon' => $soon, 'empty' => $empty, 'unpicked' => $unpicked];
    }

    /**
     * The seats with everything the page shows: names, injectors, the pilot's own ship, implants.
     *
     * @param  array{seats: list<array{fit: int, account: string|null, character_id: int|null, missing: array<int, int>, missing_points: int, seconds: int}>}  $match
     * @param  array{labels: array<string, array{name: string, owner: string, omega: bool|null}>, known: list<int>, total_sp: array<int, int>}  $crew
     * @param  list<int>  $shipsOf  characters whose hangars may be looked at
     * @return array{rows: list<array<string, mixed>>, skill_names: array<int, string>}
     */
    public function details(array $match, array $crew, array $shipsOf): array
    {
        $pilots = array_values(array_unique(array_filter(array_column($match['seats'], 'character_id'))));
        $skillIds = array_values(array_unique(array_merge([], ...array_map(fn (array $seat): array => array_keys($seat['missing']), $match['seats']))));
        $skillNames = $this->skills->names($skillIds);
        $names = CharacterInfo::query()->whereIn('character_id', $pilots)->pluck('name', 'character_id');
        $trained = [];
        foreach ($skillIds === [] ? [] : CharacterSkill::query()->whereIn('character_id', $pilots)->whereIn('skill_id', $skillIds)->get(['character_id', 'skill_id', 'trained_skill_level']) as $row) {
            $trained[(int) $row->character_id][(int) $row->skill_id] = (int) $row->trained_skill_level;
        }
        $implants = CharacterImplant::query()->whereIn('character_id', $pilots)->selectRaw('character_id, COUNT(*) as n')->groupBy('character_id')->pluck('n', 'character_id');
        $ships = $this->ships(array_values(array_intersect($pilots, $shipsOf)), array_values(array_unique(array_column($match['seats'], 'fit'))));

        $rows = [];
        foreach ($match['seats'] as $seat) {
            $fit = $this->fits[$seat['fit']];
            $id = $seat['character_id'];
            $row = ['fit_id' => $seat['fit'], 'fit' => (string) $fit['fit']->name, 'hull' => (string) ($fit['fit']->ship->typeName ?? ''), 'hull_id' => $fit['hull'], 'account' => $seat['account'] === null ? null : $crew['labels'][$seat['account']], 'character_id' => $id];
            if ($id !== null) {
                $row += [
                    'name' => (string) ($names[$id] ?? $id),
                    'missing_points' => $seat['missing_points'],
                    'seconds' => $seat['seconds'],
                    'injectors' => SkillMath::injectorsFor($crew['total_sp'][$id], $seat['missing_points']),
                    'skills' => $seat['missing'],
                    'text' => SkillMath::planText($seat['missing'], $skillNames, array_intersect_key($trained[$id] ?? [], $seat['missing'])),
                    'ship' => $ships[$seat['fit']][$id] ?? null,
                    'ship_known' => in_array($id, $shipsOf, true),
                    'implants' => (int) ($implants[$id] ?? 0),
                ];
            }
            $rows[] = $row;
        }

        return ['rows' => $rows, 'skill_names' => $skillNames];
    }

    /**
     * The skills a fit needs to be flown: the ship, every module, drone and script in it.
     *
     * @return array<int, int> skill => level
     */
    public function requirements(int $fitId): array
    {
        $this->loadFits([$fitId]);

        return $this->fits[$fitId]['required'] ?? [];
    }

    /**
     * @param  list<int>  $fitIds
     */
    private function loadFits(array $fitIds): void
    {
        $todo = array_values(array_unique(array_filter($fitIds, fn (int $id): bool => $id > 0 && ! array_key_exists($id, $this->fits))));
        if ($todo === []) {
            return;
        }
        $found = Fitting::query()->with(['items', 'ship'])->whereIn('fitting_id', $todo)->get()->keyBy('fitting_id');
        foreach ($todo as $id) {
            $fit = $found->get($id);
            if ($fit === null) {
                $this->fits[$id] = null;

                continue;
            }
            $items = $fit->items->where('flag', '!=', EsiFitConverter::FLAG_CARGO);
            $this->fits[$id] = [
                'fit' => $fit,
                'required' => $this->skills->requiredFor($items->pluck('type_id')->push($fit->ship_type_id)->map(fn ($type): int => (int) $type)->unique()->values()->all()),
                'modules' => $items->reject(fn ($item): bool => in_array((int) $item->flag, [EsiFitConverter::FLAG_DRONE_BAY, EsiFitConverter::FLAG_FIGHTER_BAY], true))
                    ->groupBy('type_id')->map(fn (Collection $same): int => (int) $same->sum('quantity'))->all(),
                'hull' => (int) $fit->ship_type_id,
            ];
        }
    }

    /**
     * @param  list<int>  $known
     * @return array<int, array{missing: array<int, int>, missing_points: int, seconds: int, done_points: int, total_points: int}>
     */
    private function status(int $fitId, array $known): array
    {
        return $this->status[$fitId.':'.implode(',', $known)] ??= $this->skills->compare($known, $this->fits[$fitId]['required'] ?? []);
    }

    /**
     * Each character's own ship that's closest to a fit: its name, and how much of the fit is on it.
     *
     * @param  list<int>  $characterIds
     * @param  list<int>  $fitIds
     * @return array<int, array<int, array{percent: int, name: string}>> fit => character => ship
     */
    private function ships(array $characterIds, array $fitIds): array
    {
        $hulls = [];
        foreach ($fitIds as $id) {
            $hulls[$id] = $this->fits[$id]['hull'];
        }
        if ($characterIds === [] || $hulls === []) {
            return [];
        }
        $ships = CharacterAsset::query()->whereIn('character_id', $characterIds)->whereIn('type_id', array_values(array_unique($hulls)))
            ->get(['item_id', 'character_id', 'type_id', 'is_singleton', 'name']);
        $on = [];
        foreach (DB::table('character_assets')->whereIn('location_id', $ships->pluck('item_id'))->where('location_flag', 'like', '%Slot%')->get(['location_id', 'type_id']) as $row) {
            $on[(int) $row->location_id][(int) $row->type_id] = ($on[(int) $row->location_id][(int) $row->type_id] ?? 0) + 1;
        }
        $out = [];
        foreach ($hulls as $fitId => $hull) {
            foreach ($ships->where('type_id', $hull) as $ship) {
                $percent = FleetMatch::fitted($this->fits[$fitId]['modules'], $on[(int) $ship->item_id] ?? []);
                if ($percent > ($out[$fitId][(int) $ship->character_id]['percent'] ?? -1)) {
                    $out[$fitId][(int) $ship->character_id] = ['percent' => $percent, 'name' => (string) $ship->name];
                }
            }
        }

        return $out;
    }
}
