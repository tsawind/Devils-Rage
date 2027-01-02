<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Http\Controllers;

use DevilsRage\Seat\Models\Account;
use DevilsRage\Seat\Models\AppFile;
use DevilsRage\Seat\Models\AppKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Seat\Web\Http\Controllers\Controller;
use Seat\Web\Models\User;

/**
 * 7 Dec (Tsa: "use the app to access and do the stuff for SeAT so we can have much more
 * responsive feel"): what the Devils app does with its own key (AppKeyAuth), and the keys.
 *
 * Only what the app's allowlist sends arrives here: account numbers, which characters are on
 * which account, Omega and PLEX, launch groups, and files the person chose to keep here. Never
 * spy characters or EVE login names (the app keeps those on the PC).
 */
class AppApiController extends Controller
{
    private const MAX_KEYS = 10;

    // ---- Keys (signed in to SeAT) ----

    /** A new key for the app asking (shown once). */
    public function makeKey(Request $request): JsonResponse
    {
        $user = auth()->user();
        $name = trim((string) $request->input('name', 'Devils app'));
        $keys = AppKey::query()->where('user_id', $user->id)->whereNull('revoked_at')->orderBy('id')->get();
        // The oldest go when there are too many (a PC reinstalled many times).
        foreach ($keys->slice(0, max(0, $keys->count() - self::MAX_KEYS + 1)) as $old) {
            $old->forceFill(['revoked_at' => now()])->save();
        }
        [$plain, $row] = AppKey::make((int) $user->id, $name !== '' ? $name : 'Devils app');

        return response()->json(['key' => $plain, 'id' => $row->id]);
    }

    public function keys(): JsonResponse
    {
        $keys = AppKey::query()->where('user_id', auth()->id())->orderByDesc('id')->get()
            ->map(fn (AppKey $k): array => ['id' => $k->id, 'name' => $k->name, 'made' => $k->created_at?->getTimestamp(), 'used' => $k->last_used_at?->getTimestamp(), 'revoked' => $k->revoked_at !== null]);

        return response()->json(['keys' => $keys]);
    }

    public function revokeKey(AppKey $appKey): JsonResponse
    {
        abort_unless($appKey->user_id === (int) auth()->id(), 403);
        $appKey->forceFill(['revoked_at' => now()])->save();

        return response()->json(['revoked' => true]);
    }

    // ---- With the key ----

    /** Who the key is (the app shows it). */
    public function me(): JsonResponse
    {
        $user = auth()->user();

        return response()->json(['user_id' => (int) $user->id, 'name' => (string) ($user->main_character->name ?? $user->name ?? '')]);
    }

    /**
     * Omega and PLEX of your accounts, as this PC's launcher shows them, by EVE account number
     * (launcher_user_id). Only accounts already yours are changed.
     */
    public function accountsInfo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'accounts' => ['present', 'array', 'max:200'],
            'accounts.*.launcher_user_id' => ['required', 'integer'],
            'accounts.*.omega_until' => ['nullable', 'date'],
            'accounts.*.plex' => ['nullable', 'integer', 'between:0,100000000'],
        ]);
        $saved = 0;
        foreach ($data['accounts'] as $row) {
            $account = Account::query()->where('user_id', auth()->id())->where('launcher_user_id', (int) $row['launcher_user_id'])->first();
            if ($account === null) {
                continue;
            }
            $change = [];
            if (! empty($row['omega_until'])) {
                $change['omega_until'] = $row['omega_until'];
            }
            if (array_key_exists('plex', $row) && $row['plex'] !== null && (int) $row['plex'] !== $account->plex_vault) {
                $change['plex_vault'] = (int) $row['plex'];
                $change['plex_vault_at'] = now();
            }
            if ($change !== []) {
                $account->update($change);
                $saved++;
            }
        }

        return response()->json(['saved' => $saved]);
    }

    /** Your files here, and the setups others shared. */
    public function files(): JsonResponse
    {
        $me = (int) auth()->id();
        $files = AppFile::query()
            ->where('ready', true)
            ->where(fn ($q) => $q->where('user_id', $me)->orWhere(fn ($s) => $s->where('shared', true)->where('kind', 'setup')))
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        // 1 Jan: whose a shared setup is, by main character.
        $names = User::query()->whereIn('id', $files->where('user_id', '!=', $me)->pluck('user_id')->unique())->get()
            ->mapWithKeys(fn (User $u): array => [(int) $u->id => (string) ($u->main_character->name ?? $u->name ?? '')]);
        $files = $files->map(fn (AppFile $f): array => $f->summary($me) + ['by' => $names[$f->user_id] ?? null]);

        return response()->json(['files' => $files, 'chunk' => AppFile::CHUNK]);
    }

    /** Start an upload: kind, name, size. Its id; then its pieces in order, then done. */
    public function startFile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', AppFile::KINDS)],
            'name' => ['required', 'string', 'max:120'],
            'bytes' => ['required', 'integer', 'min:1'],
        ]);
        if (! AppFile::nameOk($data['name'])) {
            return response()->json(['message' => 'That name has characters a file name can\'t have.'], 422);
        }
        $me = (int) auth()->id();
        $used = (int) AppFile::query()->where('user_id', $me)->sum('bytes');
        if (! AppFile::fits($used, (int) $data['bytes'])) {
            return response()->json(['message' => 'Too big, or your space on SeAT is full (delete an old save file).'], 422);
        }
        // Half-finished uploads older than a day go.
        foreach (AppFile::query()->where('user_id', $me)->where('ready', false)->where('created_at', '<', now()->subDay())->get() as $stale) {
            @unlink($stale->path());
            $stale->delete();
        }
        $file = AppFile::query()->create(['user_id' => $me, 'kind' => $data['kind'], 'name' => $data['name'], 'expected' => (int) $data['bytes'], 'bytes' => 0, 'ready' => false]);
        @mkdir(dirname($file->path()), 0770, true);
        file_put_contents($file->path(), '');

        return response()->json(['id' => $file->id, 'chunk' => AppFile::CHUNK]);
    }

    /** One piece (the raw request body), appended in order. */
    public function putChunk(Request $request, AppFile $appFile, int $index): JsonResponse
    {
        abort_unless($appFile->user_id === (int) auth()->id() && ! $appFile->ready, 403);
        $body = $request->getContent();
        if ($index !== intdiv($appFile->bytes, AppFile::CHUNK) || strlen($body) === 0 || strlen($body) > AppFile::CHUNK || $appFile->bytes + strlen($body) > $appFile->expected) {
            return response()->json(['message' => 'That piece isn\'t the next one.', 'have' => $appFile->bytes], 409);
        }
        file_put_contents($appFile->path(), $body, FILE_APPEND);
        $appFile->forceFill(['bytes' => $appFile->bytes + strlen($body)])->save();

        return response()->json(['have' => $appFile->bytes]);
    }

    public function finishFile(AppFile $appFile): JsonResponse
    {
        abort_unless($appFile->user_id === (int) auth()->id(), 403);
        if ($appFile->bytes !== $appFile->expected || ! is_file($appFile->path()) || filesize($appFile->path()) !== $appFile->bytes) {
            return response()->json(['message' => 'Not all of it arrived: send it again.'], 409);
        }
        $appFile->forceFill(['ready' => true])->save();
        // Save files: the newest 5 are kept.
        if ($appFile->kind === 'save') {
            $old = AppFile::query()->where('user_id', $appFile->user_id)->where('kind', 'save')->where('ready', true)->orderByDesc('id')->skip(5)->take(100)->get();
            foreach ($old as $f) {
                @unlink($f->path());
                $f->delete();
            }
        }

        return response()->json(['ready' => true, 'id' => $appFile->id]);
    }

    /** One piece of a file (yours, or a shared setup). */
    public function getChunk(AppFile $appFile, int $index): Response
    {
        $mine = $appFile->user_id === (int) auth()->id();
        abort_unless($appFile->ready && ($mine || ($appFile->shared && $appFile->kind === 'setup')), 404);
        $handle = fopen($appFile->path(), 'rb');
        abort_if($handle === false, 404);
        fseek($handle, $index * AppFile::CHUNK);
        $piece = (string) fread($handle, AppFile::CHUNK);
        fclose($handle);

        return response($piece, 200, ['Content-Type' => 'application/octet-stream', 'X-Total' => (string) $appFile->bytes]);
    }

    public function shareFile(Request $request, AppFile $appFile): JsonResponse
    {
        abort_unless($appFile->user_id === (int) auth()->id() && $appFile->kind === 'setup', 403);
        $appFile->forceFill(['shared' => $request->boolean('shared')])->save();

        return response()->json(['shared' => $appFile->shared]);
    }

    public function deleteFile(AppFile $appFile): JsonResponse
    {
        abort_unless($appFile->user_id === (int) auth()->id(), 403);
        @unlink($appFile->path());
        $appFile->delete();

        return response()->json(['deleted' => true]);
    }
}
