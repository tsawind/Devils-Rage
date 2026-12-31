<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Http\Controllers;

use CryptaTech\Seat\Fitting\Models\Fitting;
use DevilsRage\Seat\Models\Fleet;
use DevilsRage\Seat\Models\SkillPlan;
use DevilsRage\Seat\Services\ExtractionValue;
use DevilsRage\Seat\Services\FleetReadiness;
use DevilsRage\Seat\Services\JitaPrices;
use DevilsRage\Seat\Services\Leadership;
use DevilsRage\Seat\Services\ViewAs;
use DevilsRage\Seat\Services\ViewMode;
use DevilsRage\Seat\Skills\FleetShips;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Seat\Web\Http\Controllers\Controller;
use Seat\Web\Models\User;

/**
 * 30 Dec: Fleet readiness: a fleet against your accounts: who flies what with the least left to
 * train, and what each still needs.
 *
 * 31 Dec (Tsa: "Do the fleet planner too"): the Fleet planner: several saved fleets side by side,
 * the corp's and your own, against everyone (leaders) or yourself, and a skill plan out of any fit.
 */
class FleetReadyController extends Controller
{
    /**
     * Ideas to begin with: names, ships and numbers from what Tsa wrote down (24 to 30 Dec). Never
     * a fit: each says "pick the fit" until somebody does.
     */
    private const IDEAS = [
        'C6 sites, second group' => [['Vargur', 10], ['Claymore', 1], ['Broadsword', 1], ['Bifrost', 1]],
        'C6 sites, minimum' => [['Vargur', 3], ['Claymore', 1]],
        'Home site, two sieges' => [['Naglfar', 2], ['Naglfar Fleet Issue', 1]],
        'One-pass roll' => [['Devoter', 14]],
    ];

    /** Every fleet at a glance. */
    public function index(Request $request, FleetReadiness $readiness, Leadership $leadership): View
    {
        /** @var User $me */
        $me = auth()->user();
        $leader = $this->seesEveryone($me, $leadership);
        $onlyOmega = $request->boolean('omega');
        $members = $this->members($me, $leader);

        $fleets = $this->visible($me)->get();
        $cards = [];
        foreach ($fleets as $fleet) {
            $everyone = $leader && $fleet->user_id === null;
            $crew = $readiness->crew($everyone ? array_keys($members) : [(int) $me->id], $members, $onlyOmega);
            $cards[] = ['fleet' => $fleet, 'everyone' => $everyone, 'match' => $readiness->match($fleet->ships ?? [], $crew), 'total' => array_sum(array_column($fleet->ships ?? [], 'count'))];
        }

        return view('devilsrage::readiness.index', [
            'cards' => $cards,
            'leader' => $leader,
            'canCorp' => $leadership->isLeader($me),
            'onlyOmega' => $onlyOmega,
            'ideas' => array_diff_key(self::IDEAS, array_flip($fleets->pluck('name')->all())),
        ]);
    }

    /** One fleet: change it, see who sits where, and who could. */
    public function show(Request $request, Fleet $fleet, FleetReadiness $readiness, Leadership $leadership, JitaPrices $prices): View
    {
        /** @var User $me */
        $me = auth()->user();
        abort_unless($this->maySee($fleet, $me), 404);
        $leader = $this->seesEveryone($me, $leadership);
        $members = $this->members($me, $leader);
        $everyone = array_keys($members);

        $chosen = $leader ? array_values(array_intersect(array_map('intval', (array) $request->query('who', [])), $everyone)) : [];
        if ($chosen === []) {
            $chosen = $leader && $fleet->user_id === null ? $everyone : [(int) $me->id];
        }
        // The form shows a change before it's saved.
        $trying = $request->has('fit') || $request->has('hull');
        $ships = $trying ? FleetShips::read((array) $request->query('fit', []), (array) $request->query('count', []), (array) $request->query('hull', [])) : ($fleet->ships ?? []);
        $onlyOmega = $request->boolean('omega');

        $crew = $readiness->crew($chosen, $members, $onlyOmega);
        $match = $readiness->match($ships, $crew);
        // Everyone's hangars are for directors, as on the Assets page; your own are always yours.
        $own = array_map('intval', $me->associatedCharacterIds());
        $details = $readiness->details($match, $crew, $leadership->isDirector($me) ? $crew['known'] : $own);
        $flying = array_filter($details['rows'], fn (array $row): bool => $row['character_id'] !== null);

        return view('devilsrage::readiness.show', [
            'fleet' => $fleet,
            'ships' => $ships,
            'trying' => $trying && $ships !== ($fleet->ships ?? []),
            'fits' => Fitting::query()->with('ship')->orderBy('name')->get(),
            'match' => $match,
            'rows' => $details['rows'],
            'skillNames' => $details['skill_names'],
            'common' => FleetShips::common(array_column($flying, 'skills')),
            'injectorPrice' => (float) ($prices->get([ExtractionValue::TYPE_INJECTOR])[ExtractionValue::TYPE_INJECTOR]['sell'] ?? 0),
            'leader' => $leader,
            'members' => $members,
            'chosen' => $chosen,
            'onlyOmega' => $onlyOmega,
            'unknown' => $crew['unknown'],
            'mayEdit' => $this->mayEdit($fleet, $me, $leadership),
            'canPlan' => $leadership->canManagePlans($me),
            'totals' => [
                'ships' => array_sum(array_column($ships, 'count')),
                'injectors' => array_sum(array_column($flying, 'injectors')),
                'no_ship' => count(array_filter($flying, fn (array $row): bool => $row['ship_known'] && $row['ship'] === null)),
                'no_implants' => count(array_filter($flying, fn (array $row): bool => $row['implants'] === 0)),
            ],
        ]);
    }

    /** A new fleet: empty, or one of the ideas (ships and numbers, the fits still to pick). */
    public function store(Request $request, Leadership $leadership): RedirectResponse
    {
        /** @var User $me */
        $me = auth()->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'corp' => ['nullable', 'boolean'],
            'idea' => ['nullable', 'string', 'max:80'],
        ], ['name.required' => 'Give the fleet a name.']);
        $corp = (bool) ($data['corp'] ?? false) && $leadership->isLeader($me);
        $ships = array_map(fn (array $ship): array => ['fit' => 0, 'hull' => $ship[0], 'count' => $ship[1]], self::IDEAS[$data['idea'] ?? ''] ?? []);
        $fleet = Fleet::query()->create([
            'user_id' => $corp ? null : $me->id,
            'name' => trim($data['name']),
            'ships' => $ships,
            'position' => (int) Fleet::query()->max('position') + 1,
        ]);

        return redirect()->route('devilsrage.fleets.show', $fleet)->with('success', $ships === [] ? 'Made. Add its ships.' : 'Made. Now pick the exact fit for each ship.');
    }

    public function update(Request $request, Fleet $fleet, Leadership $leadership): RedirectResponse
    {
        /** @var User $me */
        $me = auth()->user();
        abort_unless($this->mayEdit($fleet, $me, $leadership), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'fit' => ['nullable', 'array', 'max:'.(FleetShips::MAX_LINES + 5)],
            'fit.*' => ['nullable', 'integer'],
            'count' => ['nullable', 'array', 'max:'.(FleetShips::MAX_LINES + 5)],
            'count.*' => ['nullable', 'integer', 'min:0', 'max:'.FleetShips::MAX_SHIPS],
            'hull' => ['nullable', 'array', 'max:'.(FleetShips::MAX_LINES + 5)],
            'hull.*' => ['nullable', 'string', 'max:60'],
        ], ['name.required' => 'Give the fleet a name.']);
        $fleet->update([
            'name' => trim($data['name']),
            'notes' => $data['notes'] ?? null,
            'ships' => FleetShips::read($data['fit'] ?? [], $data['count'] ?? [], $data['hull'] ?? []),
        ]);

        return redirect()->route('devilsrage.fleets.show', $fleet)->with('success', 'Saved.');
    }

    public function destroy(Fleet $fleet, Leadership $leadership): RedirectResponse
    {
        /** @var User $me */
        $me = auth()->user();
        abort_unless($this->mayEdit($fleet, $me, $leadership), 403);
        $fleet->delete();

        return redirect()->route('devilsrage.readiness')->with('success', sprintf('"%s" removed.', $fleet->name));
    }

    /**
     * A skill plan out of a corp fit: exactly what its ship and modules ask for, nothing guessed on
     * top. Made again for the same fit, it's brought up to date.
     */
    public function skillPlan(Request $request, FleetReadiness $readiness, Leadership $leadership): RedirectResponse
    {
        abort_unless($leadership->canManagePlans(auth()->user()), 403);
        $data = $request->validate(['fit' => ['required', 'integer', 'min:1']]);
        $fit = Fitting::query()->with('ship')->where('fitting_id', $data['fit'])->firstOrFail();
        $required = $readiness->requirements((int) $data['fit']);
        if ($required === []) {
            return back()->withErrors(['fit' => 'SeAT knows no skills for that fit.']);
        }

        $name = mb_substr(($fit->ship->typeName ?? 'Ship').': '.trim((string) $fit->name), 0, 80);
        $plan = DB::transaction(function () use ($name, $required): SkillPlan {
            $plan = SkillPlan::query()->updateOrCreate(['name' => $name], ['description' => 'From the fit: the least it takes to use the ship and every module. Support skills are not in it.', 'created_by' => auth()->id()]);
            $plan->skills()->delete();
            $position = 0;
            foreach ($required as $skillId => $level) {
                $plan->skills()->create(['skill_id' => $skillId, 'level' => $level, 'position' => $position++]);
            }

            return $plan;
        });

        return redirect()->route('devilsrage.skillplans.show', $plan)->with('success', sprintf('Skill plan "%s" made from the fit: %d skills.', $name, count($required)));
    }

    /** Leaders look at the whole corp, unless they switched to seeing only their own. */
    private function seesEveryone(User $me, Leadership $leadership): bool
    {
        return $leadership->isLeader($me) && ! ViewMode::ownOnly();
    }

    /**
     * @return array<int, string>
     */
    private function members(User $me, bool $leader): array
    {
        $members = ViewAs::members();

        return $leader ? $members + [(int) $me->id => (string) ($members[(int) $me->id] ?? 'You')] : [(int) $me->id => (string) ($members[(int) $me->id] ?? 'You')];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Fleet>
     */
    private function visible(User $me)
    {
        return Fleet::query()
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $me->id))
            ->orderByRaw('user_id is not null')
            ->orderBy('position')
            ->orderBy('id');
    }

    private function maySee(Fleet $fleet, User $me): bool
    {
        return $fleet->user_id === null || $fleet->user_id === (int) $me->id;
    }

    private function mayEdit(Fleet $fleet, User $me, Leadership $leadership): bool
    {
        return $fleet->user_id === null ? $leadership->isLeader($me) : $fleet->user_id === (int) $me->id;
    }
}
