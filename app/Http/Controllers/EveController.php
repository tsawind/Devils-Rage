<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exception\CharacterNotAuthorizedException;
use App\Http\Controllers\Seat\SeatCharactersController;
use App\Services\EsiAuthService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use NicolasKion\Esi\Enums\EsiScope;
use SocialiteProviders\Eveonline\Provider;

final class EveController extends Controller
{
    /**
     * @throws ConnectionException
     */
    public function store(EsiAuthService $esiAuthService): RedirectResponse
    {
        $account_id = Session::get('add_to_account');
        /** @var array{character: int|null, scopes: list<string>|null}|null $seat_login */
        $seat_login = Session::pull('seat_login');

        $access_denied_message = 'Your character is not authorized to access this instance.';

        try {
            [$user, $character] = $esiAuthService->getUser($account_id);
        } catch (CharacterNotAuthorizedException) {
            // 30 Dec: came from SeAT's Your accounts: say it there.
            if ($seat_login !== null && Session::has('redirect_to')) {
                return redirect()->away(SeatCharactersController::withQuery((string) Session::pull('redirect_to'), ['mapper' => 'denied']));
            }

            if ($account_id) {
                return to_route('home')->notify('Access denied', message: $access_denied_message, type: 'error');
            }

            return to_route('login')->withErrors(['eve' => $access_denied_message]);
        }

        if (! $user) {
            return to_route('home')->notify('Error', message: 'Unable to retrieve user information from EVE Online. Please try again later.');
        }

        Auth::login($user, remember: true);

        // 30 Dec: SeAT's login came on here for the same character; another one was picked.
        $expected = $seat_login['character'] ?? null;
        // An ally shares only what it chose: its earlier logins, which could do more, go.
        if (is_array($seat_login['scopes'] ?? null) && $character !== null && $expected === $character->id) {
            $character->esiTokens()->where('id', '<', (int) $character->esiTokens()->max('id'))->get()->each(function (\App\Models\EsiToken $token): void {
                $token->esiScopes()->detach();
                $token->delete();
            });
        }
        if ($expected !== null && $character !== null && $expected !== $character->id && Session::has('redirect_to')) {
            Session::put('redirect_to', SeatCharactersController::withQuery((string) Session::get('redirect_to'), ['mapper' => 'other', 'picked' => $character->name]));
        }

        // Adding a character keeps the main you picked; a fresh login starts on your saved main.
        if (! $account_id) {
            $user->active_character = $user->characters->firstWhere('id', $user->preferred_character_id) ?? $character;
        }

        if ($account_id) {
            if ($redirect = Session::pull('redirect_to')) {
                return redirect($redirect)->notify('Account Updated', message: 'Your character has been added to your account.');
            }

            return to_route('home')->notify('Account Updated', message: 'Your character has been added to your account.');
        }

        $redirect = redirect()->intended(route('home'))->getTargetUrl();

        if (Str::contains($redirect, '/static/')) {
            $redirect = route('home');
        }

        if (Session::has('redirect_to')) {
            $redirect = Session::pull('redirect_to');
        }

        return redirect($redirect)->notify('Welcome back!', message: sprintf('We have successfully logged you in, %s.', $character->name));
    }

    public function show(Request $request): RedirectResponse
    {
        if ($request->query('add_to_account')) {
            $request->session()->put('add_to_account', auth()->id());
        }

        // 30 Dec: a login SeAT sent here (which character, and which permissions an ally shares).
        $seat_login = Session::pull('seat_login_start');
        $seat_login === null ? Session::forget('seat_login') : Session::put('seat_login', $seat_login);

        $eve_provider = Socialite::driver('eveonline');

        assert($eve_provider instanceof Provider);

        if ($request->boolean('without_scopes')) {
            return $eve_provider
                ->redirect();
        }

        $only = $seat_login['scopes'] ?? null;
        if (is_array($only)) {
            return $eve_provider->scopes($only)->redirect();
        }

        return $eve_provider
            ->scopes(
                $request->scopes ?
                    EsiScope::fromRequest($request->scopes)
                    : \App\Models\EsiScope::query()->where('is_default', true)->pluck('name')->toArray()
            )
            ->redirect();
    }
}
