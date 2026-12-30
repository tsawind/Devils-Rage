<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Http\Controllers;

use DevilsRage\Seat\Models\Account;
use DevilsRage\Seat\Models\FarmCharacter;
use DevilsRage\Seat\Models\Setting;
use DevilsRage\Seat\Services\FarmOverview;
use DevilsRage\Seat\Services\FarmPrices;
use DevilsRage\Seat\Services\FarmSkills;
use DevilsRage\Seat\Services\Holdings;
use DevilsRage\Seat\Services\JitaPrices;
use DevilsRage\Seat\Services\Leadership;
use DevilsRage\Seat\Services\OmegaStatus;
use DevilsRage\Seat\Services\ViewAs;
use DevilsRage\Seat\Skills\FarmMath;
use DevilsRage\Seat\Skills\TradeMath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Seat\Eveapi\Models\Character\CharacterInfo;
use Seat\Eveapi\Models\Character\CharacterSkill;
use Seat\Web\Http\Controllers\Controller;
use Seat\Web\Models\User;

/**
 * SP farming: accounts at a glance, farm characters, what an extraction earns in
 * Jita or a citadel (instant or with orders), a calculator for Omega goals, and
 * skill points that could be extracted for quick ISK.
 */
class SpFarmController extends Controller
{
    public const TYPE_PLEX = 44992;

    public const TYPE_INJECTOR = 40520;

    public const TYPE_EXTRACTOR = 40519;

    private const SKILL_ACCOUNTING = 'Accounting';

    private const SKILL_BROKER = 'Broker Relations';

    /**
     * Setting key => [label, default]. The store price lists live in FarmPrices.
     */
    public const SETTINGS = [
        'farm_price_plex' => ['PLEX price in ISK (empty = market average)', ''],
        'farm_citadel_broker' => ['Citadel broker fee % (owner fee + surcharge)', '1.0'],
    ];

    public function index(Request $request, Leadership $leadership, OmegaStatus $omega, JitaPrices $jita, FarmSkills $farmSkills, FarmOverview $overview, Holdings $holdings, FarmPrices $prices): View
    {
        // 30 Dec: an admin can look at a member's page (read only, Services/ViewAs).
        [$user, $viewing] = ViewAs::user($request);
        $admin = ViewAs::isAdmin(auth()->user());
        $members = $admin ? ViewAs::members() : [];
        $characterIds = array_map('intval', $user->associatedCharacterIds());
        $names = CharacterInfo::query()->whereIn('character_id', $characterIds)->orderBy('name')->pluck('name', 'character_id');
        $settings = $this->farmSettings();

        // Taxes from the pilot's trading character.
        $tradeLevels = $this->tradeLevels($characterIds);
        $trader = (int) (Setting::read('farm_trader_'.$user->id) ?? 0);
        if (! isset($tradeLevels[$trader])) {
            $trader = (int) (collect($tradeLevels)->sortByDesc(fn (array $levels): int => $levels['accounting'] * 10 + $levels['broker'])->keys()->first() ?? 0);
        }
        $salesTax = TradeMath::salesTax($tradeLevels[$trader]['accounting'] ?? 0);
        $fees = [
            'jita' => TradeMath::npcBrokerFee($tradeLevels[$trader]['broker'] ?? 0),
            'citadel' => (float) $settings['farm_citadel_broker'] / 100,
        ];

        // What one extraction earns, four ways.
        $orders = $jita->get([self::TYPE_INJECTOR, self::TYPE_EXTRACTOR]);
        $injector = $orders[self::TYPE_INJECTOR] ?? ['buy' => 0.0, 'sell' => 0.0, 'source' => '–'];
        $extractor = $orders[self::TYPE_EXTRACTOR] ?? ['buy' => 0.0, 'sell' => 0.0, 'source' => '–'];
        $matrix = [];
        foreach (['jita', 'citadel'] as $market) {
            foreach (['instant', 'patient'] as $mode) {
                $matrix[$market][$mode] = TradeMath::perInjector($mode, $injector, $extractor, $salesTax, $fees[$market]);
            }
        }
        $mode = in_array($request->query('mode'), ['instant', 'patient'], true) ? (string) $request->query('mode') : 'instant';
        $market = in_array($request->query('market'), ['jita', 'citadel'], true) ? (string) $request->query('market') : 'jita';
        $perExtraction = $matrix[$market][$mode]['profit'];

        $plex = $this->plexPrice($settings);
        // Per month at the cheapest bundle (24 months of Omega, 24 MCT certificates).
        $omegaMonth = $prices->omegaPlexPerMonth(24) * $plex;
        $mctMonth = $prices->mctPlexEach(24) * $plex;

        // Accounts at a glance (and characters that aren't in an account yet).
        $accounts = Account::query()->where('user_id', $user->id)->with('characters')->ordered()->get();
        $omegaStatus = $omega->forAccounts($accounts);
        $details = $overview->characters($characterIds, $matrix['jita']['instant']['profit']);
        $held = $holdings->characters($characterIds);
        $inAccounts = $accounts->flatMap(fn (Account $account) => $account->characters->pluck('character_id'))->map(fn ($id): int => (int) $id)->all();

        // Farm characters.
        $farms = FarmCharacter::query()->where('user_id', $user->id)->whereIn('character_id', $characterIds)->get()->keyBy('character_id');
        $rows = [];
        $totals = ['injectors' => 0.0, 'revenue' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
        foreach ($farms as $characterId => $farm) {
            $detail = $details[$characterId] ?? null;
            $rate = $detail['sp_per_hour'] ?? null;
            $slotCost = match ($farm->slot) {
                'omega' => $omegaMonth,
                'mct' => $mctMonth,
                default => 0.0,
            };
            $month = $rate === null ? null : FarmMath::monthly($rate / 60, $perExtraction + $extractor['sell'], $extractor['sell'], $slotCost);
            if ($month !== null) {
                foreach ($totals as $key => $value) {
                    $totals[$key] = $value + $month[$key];
                }
            }

            $rows[] = [
                'character_id' => (int) $characterId,
                'name' => (string) ($names[$characterId] ?? $characterId),
                'slot' => $farm->slot,
                'detail' => $detail,
                'month' => $month,
            ];
        }

        $extractTotal = collect($details)->sum(fn (array $detail): int => $detail['extract']['count']);

        return view('devilsrage::spfarm.index', [
            'viewAs' => ['admin' => $admin, 'viewing' => $viewing, 'user_id' => (int) $user->id, 'name' => (string) ($members[(int) $user->id] ?? $user->name), 'members' => $members],
            'everyone' => $admin && ! $viewing
                ? Cache::remember('devilsrage.spfarm.everyone', now()->addMinutes(10), fn (): array => $this->everyone(array_keys($members), $members, $overview, $holdings, $omega, $matrix['jita']['instant']['profit']))
                : [],
            'names' => $names,
            'accounts' => $accounts,
            'omega' => $omegaStatus,
            'holdings' => $holdings->accounts($accounts, $held),
            'details' => $details,
            'loose' => $names->except($inAccounts),
            'rows' => $rows,
            'totals' => $totals,
            'farmIds' => $farms->keys()->map(fn ($id): int => (int) $id)->all(),
            'others' => $names->except($farms->keys()->all()),
            'slots' => FarmCharacter::SLOTS,
            'catalogue' => $farmSkills->catalogue(),
            'injector' => $injector,
            'extractor' => $extractor,
            'matrix' => $matrix,
            'mode' => $mode,
            'market' => $market,
            'salesTax' => $salesTax,
            'fees' => $fees,
            'trader' => $trader,
            'tradeLevels' => $tradeLevels,
            'plex' => $plex,
            'plexSource' => Setting::read('farm_price_plex') !== null ? 'set by leaders' : 'market average',
            'omegaMonth' => $omegaMonth,
            'mctMonth' => $mctMonth,
            'extractTotal' => $extractTotal,
            'extractIsk' => $extractTotal * $matrix['jita']['instant']['profit'],
            'calculator' => [
                'plex' => $plex,
                'lists' => $prices->lists(),
                'perExtraction' => $matrix,
                'accounts' => $accounts->count(),
                'omegaAccounts' => collect($omegaStatus)->filter(fn (array $om): bool => in_array($om['state'], ['ok', 'soon', 'auto'], true))->count(),
                'mctSlots' => (int) $accounts->sum('mct_slots'),
                'have' => [
                    'plex' => array_sum(array_column($held, 'plex')) + (int) $accounts->sum('plex_vault'),
                    'isk' => array_sum(array_column($held, 'isk')),
                ],
            ],
            'priceLists' => collect(FarmPrices::LISTS)->map(fn (array $list, string $key): array => [
                'label' => $list['label'],
                'amount' => $list['amount'],
                'unit' => $list['unit'],
                'rows' => $prices->lists()[$key],
            ])->all(),
            'settings' => collect(self::SETTINGS)->map(fn (array $setting, string $key): array => [
                'label' => $setting[0],
                'value' => $settings[$key],
            ])->all(),
            'canEditSettings' => ! $viewing && $leadership->isLeader($user),
        ]);
    }

    /**
     * 30 Dec: every member's spare skill points and money in one table, for admins.
     *
     * @param  list<int>  $userIds
     * @param  array<int, string>  $names
     * @return list<array{user_id: int, name: string, characters: int, extractions: int, isk: float, wallets: float, plex: int, accounts: int, omega: int}>
     */
    private function everyone(array $userIds, array $names, FarmOverview $overview, Holdings $holdings, OmegaStatus $omega, float $profit): array
    {
        $rows = [];
        foreach (User::query()->whereIn('id', $userIds)->get() as $member) {
            $ids = array_map('intval', $member->associatedCharacterIds());
            $details = $overview->characters($ids, $profit);
            $held = $holdings->characters($ids);
            $accounts = Account::query()->where('user_id', $member->id)->with('characters')->ordered()->get();
            $rows[] = [
                'user_id' => (int) $member->id,
                'name' => (string) ($names[(int) $member->id] ?? $member->name),
                'characters' => count($ids),
                'extractions' => (int) collect($details)->sum(fn (array $detail): int => $detail['extract']['count']),
                'isk' => (float) collect($details)->sum(fn (array $detail): float => (float) $detail['extract']['isk']),
                'wallets' => (float) array_sum(array_column($held, 'isk')),
                'plex' => (int) (array_sum(array_column($held, 'plex')) + $accounts->sum('plex_vault')),
                'accounts' => $accounts->count(),
                'omega' => collect($omega->forAccounts($accounts))->filter(fn (array $om): bool => in_array($om['state'], ['ok', 'soon', 'auto'], true))->count(),
            ];
        }
        usort($rows, fn (array $a, array $b): int => $b['isk'] <=> $a['isk']);

        return $rows;
    }

    public function store(Request $request): RedirectResponse
    {
        $user = auth()->user();
        $data = $request->validate([
            'character_id' => ['required', 'integer', Rule::in($user->associatedCharacterIds())],
            'slot' => ['required', Rule::in(array_keys(FarmCharacter::SLOTS))],
        ], [
            'character_id.in' => 'That character is not one of yours.',
        ]);

        FarmCharacter::query()->updateOrCreate(
            ['character_id' => (int) $data['character_id']],
            ['user_id' => $user->id, 'slot' => $data['slot']],
        );

        return back()->with('success', 'Farm character saved.');
    }

    public function destroy(int $characterId): RedirectResponse
    {
        FarmCharacter::query()->where('user_id', auth()->id())->whereKey($characterId)->delete();

        return back()->with('success', 'Taken off the farm list.');
    }

    /**
     * The character whose Accounting / Broker Relations set the taxes.
     */
    public function trader(Request $request): RedirectResponse
    {
        $user = auth()->user();
        $data = $request->validate([
            'character_id' => ['required', 'integer', Rule::in($user->associatedCharacterIds())],
        ]);
        Setting::write('farm_trader_'.$user->id, (string) $data['character_id']);

        return back()->with('success', 'Trading character saved.');
    }

    public function settings(Request $request, Leadership $leadership, FarmPrices $prices): RedirectResponse
    {
        abort_unless($leadership->isLeader(auth()->user()), 403);

        $rules = [
            'prices' => ['array'],
            'prices.*' => ['array', 'max:20'],
            'prices.*.*' => ['array'],
            'prices.*.*.*' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
        ];
        foreach (array_keys(self::SETTINGS) as $key) {
            $rules[$key] = ['nullable', 'numeric', 'min:0', 'max:1000000000000'];
        }
        $data = $request->validate($rules);

        DB::transaction(function () use ($data, $prices): void {
            foreach (array_keys(self::SETTINGS) as $key) {
                Setting::write($key, isset($data[$key]) ? (string) $data[$key] : null);
            }
            $prices->save($data['prices'] ?? []);
        });

        return back()->with('success', 'Farm numbers saved for everyone.');
    }

    /**
     * @return array<string, string>
     */
    private function farmSettings(): array
    {
        return collect(self::SETTINGS)->map(fn (array $setting, string $key): string => (string) Setting::read($key, $setting[1]))->all();
    }

    /**
     * @param  array<string, string>  $settings
     */
    private function plexPrice(array $settings): float
    {
        if ($settings['farm_price_plex'] !== '') {
            return (float) $settings['farm_price_plex'];
        }

        // PLEX trades on its own global market, not in Jita: use SeAT's market average.
        return (float) (DB::table('market_prices')->where('type_id', self::TYPE_PLEX)->get(['average', 'average_price'])
            ->map(fn ($row): float => (float) ($row->average > 0 ? $row->average : $row->average_price))
            ->first() ?? 0);
    }

    /**
     * @param  list<int>  $characterIds
     * @return array<int, array{accounting: int, broker: int}>
     */
    private function tradeLevels(array $characterIds): array
    {
        $ids = DB::table('invTypes')
            ->whereIn('typeName', [self::SKILL_ACCOUNTING, self::SKILL_BROKER])
            ->pluck('typeID', 'typeName');
        $rows = CharacterSkill::query()
            ->whereIn('character_id', $characterIds)
            ->whereIn('skill_id', $ids->values()->all())
            ->get(['character_id', 'skill_id', 'trained_skill_level']);

        $levels = array_fill_keys($characterIds, ['accounting' => 0, 'broker' => 0]);
        foreach ($rows as $row) {
            $key = (int) $row->skill_id === (int) ($ids[self::SKILL_ACCOUNTING] ?? 0) ? 'accounting' : 'broker';
            $levels[(int) $row->character_id][$key] = (int) $row->trained_skill_level;
        }

        return $levels;
    }
}
