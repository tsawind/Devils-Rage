<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Tracking\ReportAppLocationAction;
use App\Models\Character;
use App\Models\Map;
use App\Models\Solarsystem;
use App\Support\AppPresence;
use App\Support\LocalMapper;
use App\Support\MapCopy;
use App\Support\MapCopyChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * 1 Jan 2027: what the desktop app tells the mapper on the same PC. Everything here needs the key
 * the app made when it started this mapper (LocalMapper).
 */
final class LocalMapperController extends Controller
{
    /** The app opens this; the pilot lands on the map, signed in. */
    public function enter(Request $request): RedirectResponse
    {
        abort_unless(LocalMapper::opens((string) $request->query('key', '')), 403);
        $user = LocalMapper::user();
        abort_if($user === null, 409, 'The app hasn\'t said who flies on this PC yet.');
        Auth::login($user, remember: true);
        $request->session()->regenerate();

        $asked = Map::query()->find($request->integer('map'));
        $map = $asked instanceof Map ? $asked : LocalMapper::map($user);

        return $map instanceof Map ? to_route('maps.show', $map) : to_route('home');
    }

    /**
     * Who flies on this PC.
     *
     * @throws Throwable
     */
    public function pilots(Request $request): JsonResponse
    {
        $this->guard($request);
        $data = $request->validate([
            'pilots' => ['required', 'array', 'min:1', 'max:500'],
            'pilots.*.id' => ['required', 'integer', 'min:1'],
            'pilots.*.name' => ['required', 'string', 'max:64'],
            'main' => ['nullable', 'integer'],
        ]);
        /** @var list<array{id: int, name: string}> $pilots */
        $pilots = $data['pilots'];
        $user = LocalMapper::pilots($pilots, isset($data['main']) ? (int) $data['main'] : null);

        return response()->json(['pilots' => $user->characters()->count(), 'map' => LocalMapper::map($user)?->id]);
    }

    /** Who is where, and whose clients are open (EVE's chat logs and window titles). */
    public function report(Request $request, ReportAppLocationAction $action): JsonResponse
    {
        $this->guard($request);
        $data = $request->validate([
            'locations' => ['array', 'max:500'],
            'locations.*.id' => ['required', 'integer'],
            'locations.*.system' => ['required', 'string', 'max:64'],
            'open' => ['nullable', 'array', 'max:200'],
            'open.*' => ['string', 'max:64'],
        ]);
        $user = LocalMapper::user();
        if ($user === null) {
            return response()->json(['moved' => 0]);
        }
        $moved = 0;
        foreach ((array) ($data['locations'] ?? []) as $report) {
            $character = $user->characters()->find((int) $report['id']);
            $system = Solarsystem::query()->where('name', (string) $report['system'])->first();
            if ($character instanceof Character && $system instanceof Solarsystem && $action->handle($character, $system)) {
                $moved++;
            }
        }
        if (is_array($data['open'] ?? null)) {
            AppPresence::open($user, array_values(array_map(strval(...), $data['open'])), null);
        }

        return response()->json(['moved' => $moved]);
    }

    /**
     * A copy of the corp's map, as the app fetched it.
     *
     * @throws Throwable
     */
    public function copy(Request $request): JsonResponse
    {
        $this->guard($request);
        $copy = $request->json()->all();
        abort_unless(($copy['version'] ?? null) === MapCopy::VERSION && (int) ($copy['map']['id'] ?? 0) > 0 && is_array($copy['rows'] ?? null), 422, 'Not a map this mapper can read.');
        $user = LocalMapper::user();
        $main = $user?->characters()->first();
        abort_if($user === null || $main === null, 409, 'The app hasn\'t said who flies on this PC yet.');
        $id = (int) $copy['map']['id'];
        if (MapCopy::changedHere($id) && ! $request->boolean('over')) {
            return response()->json(['taken' => false, 'why' => 'changed-here'], 409);
        }
        $map = MapCopy::take($copy, $main->id);
        LocalMapper::settle($user, $map);

        return response()->json(['taken' => true, 'map' => $map->id, 'name' => $map->name]);
    }

    /** What was done here since the copy, to go back to the corp's map. */
    public function changes(Request $request): JsonResponse
    {
        $this->guard($request);

        return response()->json(['changes' => MapCopyChanges::here($request->integer('map'))]);
    }

    /** What the app shows about it. */
    public function state(Request $request): JsonResponse
    {
        $this->guard($request);

        return response()->json([
            'pilots' => LocalMapper::user()?->characters()->count() ?? 0,
            'maps' => Map::query()->orderBy('id')->get()->map(fn (Map $map): array => [
                'id' => $map->id,
                'name' => $map->name,
                'systems' => $map->mapSolarsystems()->whereNull('hidden_at')->count(),
                'copied_at' => MapCopy::note($map->id)['at'] ?? null,
                'there' => MapCopy::note($map->id)['there'] ?? null,
                'changed_here' => MapCopy::changedHere($map->id),
            ])->values()->all(),
        ]);
    }

    private function guard(Request $request): void
    {
        abort_unless(LocalMapper::opens((string) $request->header('X-Local-Key', '')), 403);
    }
}
