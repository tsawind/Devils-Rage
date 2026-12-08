<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Http\Middleware;

use Closure;
use DevilsRage\Seat\Models\AppKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Seat\Web\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * 7 Dec: the Devils app's own API. A request carries "Authorization: Bearer drk_..." (made once
 * on SeAT, signed in; revocable there). It acts as that person, for this request only.
 */
class AppKeyAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = AppKey::findByPlain((string) $request->bearerToken());
        $user = $key !== null ? User::query()->find($key->user_id) : null;
        if ($key === null || $user === null) {
            return response()->json(['message' => 'That app key isn\'t known (made again from the app: Your accounts → SeAT).'], 401);
        }
        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinutes(5))) {
            $key->forceFill(['last_used_at' => now()])->save();
        }
        Auth::setUser($user);

        return $next($request);
    }
}
