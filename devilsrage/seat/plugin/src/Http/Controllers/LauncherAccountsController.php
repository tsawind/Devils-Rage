<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Http\Controllers;

use DevilsRage\Seat\Models\Account;
use DevilsRage\Seat\Models\AccountCharacter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Seat\Web\Http\Controllers\Controller;

/**
 * Group Your accounts from the EVE launcher's logs on the member's PC: the app reads which
 * characters the launcher loaded for each EVE account, keeps only characters this SeAT knows
 * for the member (mine.json), and sends those groups here.
 */
class LauncherAccountsController extends Controller
{
    /** The member's own character IDs, so the app never sends characters SeAT doesn't know. */
    public function mine(): JsonResponse
    {
        return response()->json(['character_ids' => array_map('intval', auth()->user()->associatedCharacterIds())]);
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'accounts' => ['required', 'array', 'max:200'],
            'accounts.*.user_id' => ['required', 'integer', 'min:1'],
            'accounts.*.character_ids' => ['required', 'array', 'max:3'],
            'accounts.*.character_ids.*' => ['integer'],
        ]);
        $user = auth()->user();
        $mine = array_map('intval', $user->associatedCharacterIds());
        $created = 0;
        $moved = 0;
        DB::transaction(function () use ($data, $user, $mine, &$created, &$moved): void {
            foreach ($data['accounts'] as $group) {
                $ids = array_values(array_intersect(array_map('intval', $group['character_ids']), $mine));
                if ($ids === []) {
                    continue;
                }
                $links = AccountCharacter::query()->whereIn('character_id', $ids)->with('account')->get()
                    ->filter(fn (AccountCharacter $l) => (int) $l->account->user_id === (int) $user->id);
                // The account already matched to this launcher account, else the one holding most of them, else a new one.
                $account = Account::query()->where('user_id', $user->id)->where('launcher_user_id', $group['user_id'])->first()
                    ?? $links->groupBy('account_id')->sortByDesc(fn ($l) => $l->count())->first()?->first()?->account;
                if ($account === null) {
                    $nickname = 'Account '.$group['user_id'];
                    $account = Account::query()->firstOrCreate(['user_id' => $user->id, 'nickname' => $nickname]);
                    $created++;
                }
                Account::query()->where('user_id', $user->id)->where('launcher_user_id', $group['user_id'])->whereKeyNot($account->id)->update(['launcher_user_id' => null]);
                $account->update(['launcher_user_id' => $group['user_id']]);
                foreach ($ids as $characterId) {
                    $link = $links->firstWhere('character_id', $characterId);
                    if ($link !== null && (int) $link->account_id === (int) $account->id) {
                        continue;
                    }
                    if (AccountCharacter::query()->where('account_id', $account->id)->count() >= Account::MAX_CHARACTERS) {
                        continue;
                    }
                    if ($link !== null) {
                        $link->update(['account_id' => $account->id, 'position' => (int) AccountCharacter::query()->where('account_id', $account->id)->max('position') + 1]);
                    } elseif (! AccountCharacter::query()->where('character_id', $characterId)->exists()) {
                        $account->characters()->create(['character_id' => $characterId, 'position' => (int) $account->characters()->max('position') + 1]);
                    }
                    $moved++;
                }
            }
        });

        return response()->json(['message' => "Your accounts: {$moved} characters placed, {$created} new accounts (rename them on Your accounts).", 'moved' => $moved, 'created' => $created]);
    }

    /**
     * 27 Nov: EVE account numbers the app learned on a PC (a character logged in there, and its
     * sign-in named the EVE account), for accounts that have none yet. Only the member's own
     * accounts, never one that has a number already, and never a number another of their
     * accounts has.
     */
    public function launcherIds(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:200'],
            'ids.*.account_id' => ['required', 'integer', 'min:1'],
            'ids.*.launcher_user_id' => ['required', 'integer', 'min:1'],
        ]);
        $user = auth()->user();
        $saved = 0;
        DB::transaction(function () use ($data, $user, &$saved): void {
            foreach ($data['ids'] as $pair) {
                $taken = Account::query()->where('user_id', $user->id)->where('launcher_user_id', $pair['launcher_user_id'])->exists();
                if ($taken) {
                    continue;
                }
                $saved += Account::query()
                    ->where('user_id', $user->id)
                    ->whereKey($pair['account_id'])
                    ->whereNull('launcher_user_id')
                    ->update(['launcher_user_id' => $pair['launcher_user_id']]);
            }
        });

        return response()->json(['saved' => $saved]);
    }

    /**
     * 30 Nov (Tsa: "link all the different launch groups with the new launcher scans"): your own
     * launch groups become the EVE launcher's, as Peepshow last read them. Each launcher group is
     * one of your groups by name (made when missing); a row with a character puts that character
     * in it, a row without one puts the account in it at its login screen. Your own groups the
     * launcher doesn't have are removed. Corp groups (★) are left as they are.
     */
    public function launcherGroups(Request $request): JsonResponse
    {
        $data = $request->validate([
            'groups' => ['required', 'array', 'max:40'],
            'groups.*.name' => ['required', 'string', 'max:40'],
            'groups.*.rows' => ['array', 'max:100'],
            'groups.*.rows.*.launcher_user_id' => ['nullable', 'integer', 'min:1'],
            // The account's own numbered client profile ("13"), for accounts SeAT has no EVE account number for yet.
            'groups.*.rows.*.number' => ['nullable', 'integer', 'between:1,999'],
            'groups.*.rows.*.character' => ['nullable', 'string', 'max:60'],
        ]);
        $user = auth()->user();
        $accounts = Account::query()->where('user_id', $user->id)->with(['characters.character', 'characters.launchGroups', 'loginGroups'])->get();
        $byLauncher = $accounts->filter(fn (Account $a): bool => $a->launcher_user_id !== null)->keyBy(fn (Account $a): int => (int) $a->launcher_user_id);
        $byNumber = $accounts->filter(fn (Account $a): bool => LaunchGroupsController::profileFor((string) $a->nickname) !== null)->keyBy(fn (Account $a): int => (int) LaunchGroupsController::profileFor((string) $a->nickname));
        $corpNames = \DevilsRage\Seat\Models\LaunchGroup::query()->whereNull('user_id')->pluck('name')->map(fn ($n): string => mb_strtolower((string) $n))->all();
        $report = ['groups' => 0, 'characters' => 0, 'logins' => 0, 'removed' => 0, 'skipped' => []];
        DB::transaction(function () use ($data, $user, $accounts, $byLauncher, $byNumber, $corpNames, &$report): void {
            $own = \DevilsRage\Seat\Models\LaunchGroup::query()->where('user_id', $user->id)->get();
            $kept = [];
            foreach ($data['groups'] as $group) {
                $name = trim((string) $group['name']);
                if ($name === '' || in_array(mb_strtolower($name), $corpNames, true)) {
                    $report['skipped'][] = $name;

                    continue;
                }
                // 30 Nov (tsawind20 crept into PI 1 from a half-built launcher group): a group Your
                // accounts already has is the app's to keep; only a group new to it is filled in here.
                if ($own->contains(fn ($g): bool => mb_strtolower((string) $g->name) === mb_strtolower($name))) {
                    continue;
                }
                $model = \DevilsRage\Seat\Models\LaunchGroup::query()->create(['user_id' => $user->id, 'name' => $name, 'locked' => false]);
                $kept[] = (int) $model->id;
                $report['groups']++;
                $characterIds = [];
                $accountIds = [];
                foreach ($group['rows'] ?? [] as $row) {
                    $account = (isset($row['launcher_user_id']) ? $byLauncher->get((int) $row['launcher_user_id']) : null)
                        ?? (isset($row['number']) ? $byNumber->get((int) $row['number']) : null);
                    if (! $account instanceof Account) {
                        continue;
                    }
                    $wanted = trim((string) ($row['character'] ?? ''));
                    if ($wanted === '') {
                        $accountIds[] = (int) $account->id;

                        continue;
                    }
                    $link = $account->characters->first(fn (AccountCharacter $c): bool => mb_strtolower($c->displayName()) === mb_strtolower($wanted));
                    if ($link instanceof AccountCharacter) {
                        $characterIds[] = (int) $link->id;
                    }
                }
                // 30 Nov (the PI groups were wiped): only ever adds. A group made in Your accounts
                // the launcher doesn't have yet, or a member it hides (not in the launcher), stays.
                foreach ($accounts as $account) {
                    foreach ($account->characters as $link) {
                        if (in_array((int) $link->id, $characterIds, true)) {
                            $link->launchGroups()->syncWithoutDetaching([$model->id]);
                        }
                    }
                    if (in_array((int) $account->id, $accountIds, true)) {
                        $account->loginGroups()->syncWithoutDetaching([$model->id]);
                    }
                }
                $report['characters'] += count($characterIds);
                $report['logins'] += count($accountIds);
            }

        });

        return response()->json($report);
    }

    /**
     * 30 Nov: Omega end date and PLEX vault of each EVE account, as the launcher shows them
     * (Peepshow's "Read every account"), so nobody types them into Your accounts.
     */
    public function launcherStatus(Request $request): JsonResponse
    {
        $data = $request->validate([
            'accounts' => ['required', 'array', 'max:200'],
            'accounts.*.launcher_user_id' => ['nullable', 'integer', 'min:1'],
            'accounts.*.number' => ['nullable', 'integer', 'between:1,999'],
            'accounts.*.omega_until' => ['nullable', 'date_format:Y-m-d', 'after:2003-01-01', 'before:+5 years'],
            'accounts.*.alpha' => ['required', 'boolean'],
            'accounts.*.plex' => ['nullable', 'integer', 'between:0,100000000'],
        ]);
        $user = auth()->user();
        $saved = 0;
        DB::transaction(function () use ($data, $user, &$saved): void {
            foreach ($data['accounts'] as $row) {
                $account = isset($row['launcher_user_id']) ? Account::query()->where('user_id', $user->id)->where('launcher_user_id', $row['launcher_user_id'])->first() : null;
                // 30 Nov: else by its own numbered client profile ("13" ↔ account nickname 13).
                $account ??= isset($row['number']) ? Account::query()->where('user_id', $user->id)->get()->first(fn (Account $a): bool => LaunchGroupsController::profileFor((string) $a->nickname) === (string) $row['number']) : null;
                if ($account === null) {
                    continue;
                }
                $until = $row['alpha'] ? null : ($row['omega_until'] ?? $account->omega_until?->format('Y-m-d'));
                $vault = $row['plex'] ?? $account->plex_vault;
                $changes = ['omega_until' => $until, 'plex_vault' => $vault];
                if ($account->omega_until?->format('Y-m-d') !== $until) {
                    $changes['omega_reminded'] = null;
                }
                if ($vault !== $account->plex_vault) {
                    $changes['plex_vault_at'] = now();
                }
                $account->update($changes);
                $saved++;
            }
        });

        return response()->json(['saved' => $saved]);
    }
}
