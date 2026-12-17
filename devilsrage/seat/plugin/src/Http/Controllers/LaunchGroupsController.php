<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Http\Controllers;

use DevilsRage\Seat\Models\Account;
use DevilsRage\Seat\Models\AccountCharacter;
use DevilsRage\Seat\Models\LaunchGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Seat\Eveapi\Models\Character\CharacterInfo;
use Seat\Web\Http\Controllers\Controller;

/**
 * Patch 66: launch groups for the desktop app. Your accounts (SeAT) is where groups are made;
 * the app mirrors them (its pedal keys, on / off switches and previews stay on each PC).
 *
 * - json(): your accounts (number, characters in order) and every launch group you can use,
 *   members in account order then character order. The Your accounts page hands this to the
 *   app when it runs inside it.
 * - import(): groups made on one PC (e.g. imported from EVE-O Preview) become your own groups
 *   here, ticking the characters by name.
 * - Directors add corp launch groups everyone can tick ("Roll fleet", "PI run"), the way
 *   Main / Second / Third already work.
 */
class LaunchGroupsController extends Controller
{
    private const MAX_OWN_GROUPS = 20;

    private const MAX_CORP_GROUPS = 20;

    public function json(): JsonResponse
    {
        $user = auth()->user();
        $accounts = Account::query()
            ->where('user_id', $user->id)
            ->with(['characters' => fn ($query) => $query->orderBy('position')->orderBy('id'), 'characters.launchGroups', 'loginGroups'])
            ->ordered()
            ->get();
        $names = CharacterInfo::query()
            ->whereIn('character_id', $accounts->flatMap(fn (Account $a) => $a->characters->pluck('character_id'))->all())
            ->pluck('name', 'character_id');
        $groups = LaunchGroup::forUser((int) $user->id);
        // 30 Nov: docked or in space, so the app warns before logging in a character in space.
        $where = app(\DevilsRage\Seat\Services\Whereabouts::class)->of(array_map('intval', $names->keys()->all()));
        // 6 Dec: when each character last logged in (ESI), so a login screen's preview can say who
        // Enter picks at character select, even when that login happened on another PC.
        $lastLogins = \Illuminate\Support\Facades\Schema::hasTable('character_onlines')
            ? \Illuminate\Support\Facades\DB::table('character_onlines')->whereIn('character_id', $names->keys()->all())->pluck('last_login', 'character_id')
            : collect();
        // 28 Nov: login-screen members, by group (only this member's accounts).
        $logins = [];
        foreach ($accounts as $account) {
            foreach ($account->loginGroups as $group) {
                $logins[$group->id][] = ['account' => (string) $account->nickname, 'account_id' => (int) $account->id];
            }
        }

        $outAccounts = [];
        $members = [];
        foreach ($accounts as $index => $account) {
            $chars = [];
            foreach ($account->characters as $link) {
                $name = (string) ($names[$link->character_id] ?? $link->displayName());
                // 20 Nov: its access level, for the Spy / Ally / Public marks on the app's previews and bars.
                $spot = $where[(int) $link->character_id] ?? null;
                $chars[] = ['id' => (int) $link->character_id, 'name' => $name, 'level' => $link->accessLevel(), 'docked' => $spot['docked'] ?? null, 'system' => $spot['system'] ?? null, 'ship' => $spot['ship'] ?? null, 'location_at' => isset($spot['at']) ? strtotime((string) $spot['at']) : null, 'last_login' => ($at = $lastLogins[$link->character_id] ?? null) ? strtotime((string) $at) : null];
                foreach ($link->launchGroups as $group) {
                    $members[$group->id][] = ['name' => $name, 'account' => $account->nickname, 'character_id' => (int) $link->character_id];
                }
            }
            $outAccounts[] = [
                'id' => (int) $account->id,
                'nickname' => (string) $account->nickname,
                // "29" → client profile settings_29 (how Tsa numbers accounts and profiles).
                'profile' => self::profileFor((string) $account->nickname),
                'order' => $index + 1,
                // Patch 74: the EVE account it is (from the launcher), so the app knows a login
                // screen's account for certain (its sign-in token says which EVE account).
                'launcher_user_id' => $account->launcher_user_id === null ? null : (int) $account->launcher_user_id,
                'characters' => $chars,
            ];
        }

        return response()->json([
            'synced_at' => now()->getTimestamp(),
            'accounts' => $outAccounts,
            'groups' => $groups->map(fn (LaunchGroup $group): array => [
                'id' => (int) $group->id,
                'name' => (string) $group->name,
                'kind' => $group->user_id !== null ? 'own' : ($group->locked ? 'corp-slot' : 'corp'),
                'members' => $members[$group->id] ?? [],
                'logins' => $logins[$group->id] ?? [],
            ])->values()->all(),
        ]);
    }

    /** The client profile number an account nickname stands for ("29", "Acct 07" → "29", "7"). */
    public static function profileFor(string $nickname): ?string
    {
        return preg_match('/(\d{1,3})/', $nickname, $m) === 1 ? (string) (int) $m[1] : null;
    }

    public function import(Request $request): JsonResponse
    {
        $user = auth()->user();
        $data = $request->validate([
            'groups' => ['required', 'array', 'max:20'],
            'groups.*.name' => ['required', 'string', 'max:40'],
            'groups.*.members' => ['array', 'max:150'],
            'groups.*.members.*' => ['string', 'max:64'],
        ]);
        $links = AccountCharacter::query()
            ->whereIn('account_id', Account::query()->where('user_id', $user->id)->pluck('id'))
            ->get();
        $byName = [];
        $names = CharacterInfo::query()->whereIn('character_id', $links->pluck('character_id')->all())->pluck('name', 'character_id');
        foreach ($links as $link) {
            $byName[mb_strtolower((string) ($names[$link->character_id] ?? $link->displayName()))] = $link;
        }

        $made = 0;
        $ticked = 0;
        $missing = [];
        DB::transaction(function () use ($data, $user, $byName, &$made, &$ticked, &$missing): void {
            foreach ($data['groups'] as $incoming) {
                $name = trim($incoming['name']);
                $group = LaunchGroup::query()->where('user_id', $user->id)->where('name', $name)->first();
                if ($group === null) {
                    if (LaunchGroup::query()->where('user_id', $user->id)->count() >= self::MAX_OWN_GROUPS) {
                        continue;
                    }
                    if (LaunchGroup::query()->whereNull('user_id')->where('name', $name)->exists()) {
                        $name .= ' (mine)';
                    }
                    $group = LaunchGroup::query()->create(['user_id' => $user->id, 'name' => mb_substr($name, 0, 40), 'locked' => false]);
                    $made++;
                }
                foreach ($incoming['members'] ?? [] as $member) {
                    $link = $byName[mb_strtolower(trim($member))] ?? null;
                    if ($link === null) {
                        $missing[] = $member;

                        continue;
                    }
                    $group->characters()->syncWithoutDetaching([$link->id]);
                    $ticked++;
                }
            }
        });

        return response()->json([
            'made' => $made,
            'ticked' => $ticked,
            'missing' => array_values(array_unique($missing)),
        ]);
    }

    /**
     * Patch 70: the app's "New launch group" page: make (or remake) one of your own groups with
     * exactly these characters, ticked in Your accounts.
     */
    public function appSave(Request $request): JsonResponse
    {
        $user = auth()->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            // 27 Nov: may be empty: a group of login screens only (the app keeps those on the PC).
            'character_ids' => ['present', 'array', 'max:150'],
            'character_ids.*' => ['integer'],
            // 28 Nov: accounts at their login screen (Character: None in the launcher).
            'login_account_ids' => ['sometimes', 'array', 'max:150'],
            'login_account_ids.*' => ['integer'],
        ]);
        $name = trim($data['name']);
        $links = AccountCharacter::query()
            ->whereIn('account_id', Account::query()->where('user_id', $user->id)->pluck('id'))
            ->whereIn('character_id', array_map('intval', $data['character_ids']))
            ->get();
        if ($links->isEmpty() && $data['character_ids'] !== []) {
            return response()->json(['message' => 'None of those characters is in your accounts.'], 422);
        }
        // 7 Dec (Tsa: every launch group can add characters and accounts): in a corp group your
        // own characters and login screens are set; everyone else's stay as they are.
        $corp = LaunchGroup::query()->whereNull('user_id')->where('name', $name)->first();
        if ($corp !== null) {
            $mine = AccountCharacter::query()->whereIn('account_id', Account::query()->where('user_id', $user->id)->pluck('id'))->pluck('id')->all();
            $corp->characters()->detach($mine);
            $corp->characters()->attach($links->pluck('id')->all());
            if (array_key_exists('login_account_ids', $data)) {
                $myAccounts = Account::query()->where('user_id', $user->id)->pluck('id')->all();
                $corp->logins()->detach($myAccounts);
                $corp->logins()->attach(Account::query()->where('user_id', $user->id)->whereIn('id', array_map('intval', $data['login_account_ids']))->pluck('id')->all());
            }

            return response()->json(['id' => (int) $corp->id, 'ticked' => $links->count()]);
        }
        $group = LaunchGroup::query()->where('user_id', $user->id)->where('name', $name)->first();
        if ($group === null) {
            if (LaunchGroup::query()->where('user_id', $user->id)->count() >= self::MAX_OWN_GROUPS) {
                return response()->json(['message' => 'You have '.self::MAX_OWN_GROUPS.' launch groups already: delete one first.'], 422);
            }
            $group = LaunchGroup::query()->create(['user_id' => $user->id, 'name' => $name, 'locked' => false]);
        }
        $group->characters()->sync($links->pluck('id')->all());
        if (array_key_exists('login_account_ids', $data)) {
            $logins = Account::query()->where('user_id', $user->id)->whereIn('id', array_map('intval', $data['login_account_ids']))->pluck('id')->all();
            $group->logins()->sync($logins);
        }

        return response()->json(['id' => (int) $group->id, 'ticked' => $links->count()]);
    }

    /** Patch 70: delete one of your own groups from the app. */
    public function appDelete(LaunchGroup $launchGroup): JsonResponse
    {
        // 7 Dec: corp groups too, for directors (not the built-in corp slots).
        $mine = $launchGroup->user_id !== null && $launchGroup->user_id === (int) auth()->id();
        abort_unless($mine || ($launchGroup->user_id === null && ! $launchGroup->locked && Gate::allows('devilsrage-leader')), 403);
        $launchGroup->delete();

        return response()->json(['deleted' => true]);
    }

    /** 7 Dec: rename a launch group from the app: your own, or a corp group for directors. */
    public function appRename(Request $request, LaunchGroup $launchGroup): JsonResponse
    {
        $mine = $launchGroup->user_id !== null && $launchGroup->user_id === (int) auth()->id();
        abort_unless($mine || ($launchGroup->user_id === null && Gate::allows('devilsrage-leader')), 403);
        $name = trim((string) $request->validate(['name' => ['required', 'string', 'max:40']])['name']);
        $taken = LaunchGroup::query()
            ->where('id', '!=', $launchGroup->id)
            ->where('name', $name)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', auth()->id()))
            ->exists();
        if ($taken) {
            return response()->json(['message' => 'You have a launch group called that already.'], 422);
        }
        $launchGroup->update(['name' => $name]);

        return response()->json(['renamed' => true, 'name' => $name]);
    }

    /** Directors: a corp launch group every pilot can tick on their characters. */
    public function storeCorp(Request $request): RedirectResponse
    {
        abort_unless(Gate::allows('devilsrage-leader'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40', Rule::unique('devilsrage_launch_groups', 'name')->whereNull('user_id')],
        ], ['name.unique' => 'There is already a corp launch group with that name.']);
        if (LaunchGroup::query()->whereNull('user_id')->where('locked', false)->count() >= self::MAX_CORP_GROUPS) {
            return back()->withErrors(['name' => 'Up to '.self::MAX_CORP_GROUPS.' corp launch groups.']);
        }
        LaunchGroup::query()->create(['user_id' => null, 'name' => trim($data['name']), 'locked' => false, 'position' => 10]);

        return back()->with('success', 'Corp launch group "'.trim($data['name']).'" added: every pilot can tick it on their characters now.');
    }

    public function deleteCorp(LaunchGroup $launchGroup): RedirectResponse
    {
        abort_unless(Gate::allows('devilsrage-leader'), 403);
        abort_unless($launchGroup->user_id === null && ! $launchGroup->locked, 403);
        // The role groups (HD, HD Caps, Coffins, Can coffin) drive the Assets page: they stay.
        abort_unless($launchGroup->key === null, 403);
        $launchGroup->delete();

        return back()->with('success', 'Corp launch group "'.$launchGroup->name.'" removed.');
    }
}
