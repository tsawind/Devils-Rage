<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Seat\Web\Models\User;

/**
 * 18 Dec (Tsa: "As admin I want to be able to see what my member's setup looks like, maybe an
 * 'impersonate' mode like in SeAT"): a SeAT admin opens a page with ?as=<user id> and sees it as
 * that member does. Read only: the pages say so and block their buttons, and nothing here changes
 * who is signed in (every save still goes to the admin's own account), unlike SeAT's Impersonate.
 */
final class ViewAs
{
    public static function isAdmin(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return method_exists($user, 'isAdmin') ? (bool) $user->isAdmin() : (bool) ($user->admin ?? false);
    }

    /** The user to show the page for, and whether that's someone else (read only). @return array{0: User, 1: bool} */
    public static function user(Request $request): array
    {
        /** @var User $me */
        $me = auth()->user();
        $as = (int) $request->query('as', 0);
        if ($as === 0 || $as === (int) $me->id || ! self::isAdmin($me)) {
            return [$me, false];
        }
        $other = User::query()->find($as);

        return $other === null ? [$me, false] : [$other, true];
    }

    /** Everyone with a main, for the admin's picker: id → "Main name". @return array<int, string> */
    public static function members(): array
    {
        $users = User::query()->whereNotNull('main_character_id')->pluck('main_character_id', 'id');
        $names = DB::table('character_infos')->whereIn('character_id', $users->values()->all())->pluck('name', 'character_id');
        $out = [];
        foreach ($users as $id => $main) {
            $out[(int) $id] = (string) ($names[$main] ?? ('User '.$id));
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }
}
