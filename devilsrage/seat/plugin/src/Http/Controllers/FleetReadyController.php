<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Http\Controllers;

use CryptaTech\Seat\Fitting\Models\Fitting;
use DevilsRage\Seat\Fits\EsiFitConverter;
use DevilsRage\Seat\Models\Account;
use DevilsRage\Seat\Models\Setting;
use DevilsRage\Seat\Services\ExtractionValue;
use DevilsRage\Seat\Services\JitaPrices;
use DevilsRage\Seat\Services\OmegaStatus;
use DevilsRage\Seat\Services\ViewAs;
use DevilsRage\Seat\Skills\FleetMatch;
use DevilsRage\Seat\Skills\SkillCheck;
use DevilsRage\Seat\Skills\SkillMath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Seat\Eveapi\Models\Assets\CharacterAsset;
use Seat\Eveapi\Models\Character\CharacterInfo;
use Seat\Eveapi\Models\Character\CharacterSkill;
use Seat\Eveapi\Models\Clones\CharacterImplant;
use Seat\Web\Http\Controllers\Controller;
use Seat\Web\Models\User;

/**
 * 30 Dec: Fleet readiness: a fleet you set up (10 Vargurs, 1 Claymore, …) against your accounts:
 * who flies what with the least left to train, and what each still needs: skills (time, injectors),
 * the ship, implants. Admins can put several members together.
 */
class FleetReadyController extends Controller
{
    /** What a new page starts with (Tsa's second group, 29 Dec): hull => how many. */
    private const START = ['Vargur' => 10, 'Claymore' => 1, 'Broadsword' => 1, 'Bifrost' => 1];

    private const MAX_SHIPS = 40;

    public function index(Request $request, SkillCheck $skills, OmegaStatus $omega, JitaPrices $prices): View
    {
        /** @var User $me */
        $me = auth()->user();
        $admin = ViewAs::isAdmin($me);
        $members = $admin ? ViewAs::members() : [];
        $chosen = $admin ? array_values(array_intersect(array_map('intval', (array) $request->query('who', [])), array_keys($members))) : [];
        $userIds = $chosen === [] ? [(int) $me->id] : $chosen;

        $fits = Fitting::query()->with('ship')->orderBy('name')->get();
        [$lines, $guessed] = $this->lines($request, $me, $fits);

        // Every account, and each character that isn't in one, stands for one pilot at a time.
        $accounts = Account::query()->whereIn('user_id', $userIds)->with('characters')->ordered()->get();
        $omegaStatus = $omega->forAccounts($accounts);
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
        $onlyOmega = $request->boolean('omega');
        if ($onlyOmega) {
            $groups = array_filter($groups, fn (string $key): bool => $labels[$key]['omega'] === true, ARRAY_FILTER_USE_KEY);
        }
        $characterIds = array_values(array_unique(array_merge([], ...array_values($groups))));
        // SeAT has to know a character's skills to say anything about it.
        $totalSp = CharacterSkill::query()->whereIn('character_id', $characterIds)->groupBy('character_id')
            ->selectRaw('character_id, SUM(skillpoints_in_skill) as total')->pluck('total', 'character_id');
        $known = array_values(array_filter($characterIds, fn (int $id): bool => isset($totalSp[$id])));

        $seats = [];
        $status = [];
        $missing = [];
        $modules = [];
        $hulls = [];
        $picked = $lines === [] ? collect() : Fitting::query()->with(['items', 'ship'])->whereIn('fitting_id', array_keys($lines))->get()->keyBy('fitting_id');
        $needed = [];
        foreach ($lines as $fitId => $count) {
            $fit = $picked->get($fitId);
            if ($fit === null) {
                continue;
            }
            $key = 'f'.$fitId;
            $items = $fit->items->where('flag', '!=', EsiFitConverter::FLAG_CARGO);
            $required = $skills->requiredFor($items->pluck('type_id')->push($fit->ship_type_id)->map(fn ($id): int => (int) $id)->unique()->values()->all());
            $needed += array_fill_keys(array_keys($required), true);
            $status[$key] = $skills->compare($known, $required);
            $missing[$key] = array_map(fn (array $row): float => (float) $row['missing_points'], $status[$key]);
            $modules[$key] = $items->reject(fn ($item): bool => in_array((int) $item->flag, [EsiFitConverter::FLAG_DRONE_BAY, EsiFitConverter::FLAG_FIGHTER_BAY], true))
                ->groupBy('type_id')->map(fn (Collection $same): int => (int) $same->sum('quantity'))->all();
            $hulls[$key] = (int) $fit->ship_type_id;
            array_push($seats, ...array_fill(0, $count, $key));
        }
        $seats = array_slice($seats, 0, self::MAX_SHIPS);

        $names = CharacterInfo::query()->whereIn('character_id', $known)->pluck('name', 'character_id');
        $skillNames = $skills->names(array_keys($needed));
        $ships = $this->ships($known, $hulls, $modules);
        $implants = CharacterImplant::query()->whereIn('character_id', $known)->selectRaw('character_id, COUNT(*) as n')->groupBy('character_id')->pluck('n', 'character_id');
        $injector = (float) ($prices->get([ExtractionValue::TYPE_INJECTOR])[ExtractionValue::TYPE_INJECTOR]['sell'] ?? 0);

        $rows = [];
        foreach (FleetMatch::assign($seats, $groups, $missing) as $seat) {
            $fit = $picked->get((int) substr($seat['seat'], 1));
            $id = $seat['character_id'];
            $row = ['fit' => (string) $fit->name, 'hull' => (string) ($fit->ship->typeName ?? ''), 'hull_id' => $hulls[$seat['seat']], 'account' => $seat['account'] === null ? null : $labels[$seat['account']], 'character_id' => $id];
            if ($id !== null) {
                $need = $status[$seat['seat']][$id];
                $row += [
                    'name' => (string) ($names[$id] ?? $id),
                    'missing_points' => $need['missing_points'],
                    'seconds' => $need['seconds'],
                    'injectors' => SkillMath::injectorsFor((int) $totalSp[$id], $need['missing_points']),
                    'skills' => $need['missing'],
                    'text' => SkillMath::planText($need['missing'], $skillNames, $this->trained($id, array_keys($need['missing']))),
                    'ship' => $ships[$seat['seat']][$id] ?? null,
                    'implants' => (int) ($implants[$id] ?? 0),
                ];
            }
            $rows[] = $row;
        }

        $flying = array_filter($rows, fn (array $row): bool => $row['character_id'] !== null);

        return view('devilsrage::readiness.index', [
            'fits' => $fits,
            'lines' => $lines,
            'guessed' => $guessed,
            'rows' => $rows,
            'skillNames' => $skillNames,
            'injectorPrice' => $injector,
            'admin' => $admin,
            'members' => $members,
            'chosen' => $chosen,
            'onlyOmega' => $onlyOmega,
            'unknown' => count($characterIds) - count($known),
            'totals' => [
                'ships' => count($rows),
                'ready' => count(array_filter($flying, fn (array $row): bool => $row['skills'] === [])),
                'empty' => count($rows) - count($flying),
                'injectors' => array_sum(array_column($flying, 'injectors')),
                'no_ship' => count(array_filter($flying, fn (array $row): bool => $row['ship'] === null)),
                'no_implants' => count(array_filter($flying, fn (array $row): bool => $row['implants'] === 0)),
            ],
        ]);
    }

    /** Keep this fleet as yours: the page opens with it. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'fit' => ['required', 'array', 'max:12'],
            'fit.*' => ['nullable', 'integer'],
            'count' => ['required', 'array', 'max:12'],
            'count.*' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_SHIPS],
        ]);
        Setting::write($this->key(auth()->user()), (string) json_encode($this->read($data['fit'], $data['count'])));

        return redirect()->route('devilsrage.readiness')->with('success', 'Saved. This page opens with this fleet now.');
    }

    private function key(User $user): string
    {
        return 'fleet_ready_'.$user->id;
    }

    /**
     * @param  array<int|string, mixed>  $fits
     * @param  array<int|string, mixed>  $counts
     * @return array<int, int> fit id => how many
     */
    private function read(array $fits, array $counts): array
    {
        $lines = [];
        foreach ($fits as $index => $fit) {
            $count = min(self::MAX_SHIPS, (int) ($counts[$index] ?? 0));
            if ((int) $fit > 0 && $count > 0) {
                $lines[(int) $fit] = ($lines[(int) $fit] ?? 0) + $count;
            }
        }

        return $lines;
    }

    /**
     * The fleet asked for: from the form, else the saved one, else Tsa's second group with the
     * first corp fit of each hull.
     *
     * @return array{0: array<int, int>, 1: bool} fit id => how many, and whether the fits were guessed
     */
    private function lines(Request $request, User $me, Collection $fits): array
    {
        if ($request->has('fit')) {
            return [$this->read((array) $request->query('fit'), (array) $request->query('count')), false];
        }
        $saved = json_decode((string) Setting::read($this->key($me), '[]'), true);
        if (is_array($saved) && $saved !== []) {
            return [array_filter(array_map('intval', $saved), fn (int $count): bool => $count > 0), false];
        }
        $lines = [];
        foreach (self::START as $hull => $count) {
            $fit = $fits->first(fn (Fitting $fit): bool => ($fit->ship->typeName ?? null) === $hull);
            if ($fit !== null) {
                $lines[(int) $fit->fitting_id] = $count;
            }
        }

        return [$lines, true];
    }

    /**
     * Each character's best ship for a fit: how much of the fit is on it.
     *
     * @param  list<int>  $characterIds
     * @param  array<string, int>  $hulls  fit key => ship type
     * @param  array<string, array<int, int>>  $modules  fit key => type => how many
     * @return array<string, array<int, int>> fit key => character => percent
     */
    private function ships(array $characterIds, array $hulls, array $modules): array
    {
        $ships = CharacterAsset::query()->whereIn('character_id', $characterIds)->whereIn('type_id', array_values(array_unique($hulls)))
            ->get(['item_id', 'character_id', 'type_id', 'is_singleton']);
        $on = [];
        foreach (DB::table('character_assets')->whereIn('location_id', $ships->pluck('item_id'))->where('location_flag', 'like', '%Slot%')->get(['location_id', 'type_id']) as $row) {
            $on[(int) $row->location_id][(int) $row->type_id] = ($on[(int) $row->location_id][(int) $row->type_id] ?? 0) + 1;
        }
        $out = [];
        foreach ($hulls as $key => $hull) {
            foreach ($ships->where('type_id', $hull) as $ship) {
                $percent = FleetMatch::fitted($modules[$key], $on[(int) $ship->item_id] ?? []);
                $out[$key][(int) $ship->character_id] = max($out[$key][(int) $ship->character_id] ?? 0, $percent);
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $skillIds
     * @return array<int, int>
     */
    private function trained(int $characterId, array $skillIds): array
    {
        return $skillIds === [] ? [] : CharacterSkill::query()->where('character_id', $characterId)->whereIn('skill_id', $skillIds)
            ->pluck('trained_skill_level', 'skill_id')->map(fn ($level): int => (int) $level)->all();
    }
}
