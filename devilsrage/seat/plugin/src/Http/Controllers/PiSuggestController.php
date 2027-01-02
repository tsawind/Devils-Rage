<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Http\Controllers;

use DevilsRage\Seat\Models\PiTemplate as StoredTemplate;
use DevilsRage\Seat\Pi\PiSuggest;
use DevilsRage\Seat\Pi\PiTemplate;
use Illuminate\Http\JsonResponse;
use Seat\Web\Http\Controllers\Controller;

/** 1 Jan 2027: P0 → P2 templates drawn on the corp's planet scans (the PI page's Templates tab). */
class PiSuggestController extends Controller
{
    public function planets(PiSuggest $suggest): JsonResponse
    {
        return response()->json(['planets' => $suggest->planets()]);
    }

    public function options(PiSuggest $suggest, int $planet): JsonResponse
    {
        $all = $suggest->options($planet);
        if ($all === null) {
            return response()->json(['message' => 'That planet needs two of its raws scanned whole first.'], 422);
        }

        return response()->json([
            'name' => $all['planet']['name'], 'type' => $all['planet']['type'], 'placed' => $all['placed'],
            'options' => array_map(fn (array $o): array => [
                'p2' => $o['p2'], 'name' => $o['name'], 'raws' => $o['raws'], 'heat' => $o['heat'], 'heads' => $o['pair']['heads'],
                'km' => (int) round($o['pair']['km']), 'price' => $o['price'], 'scanned' => $o['scanned'], 'others' => $o['others'],
            ], $all['options']),
        ]);
    }

    public function make(PiSuggest $suggest, int $planet, int $p2): JsonResponse
    {
        $made = $suggest->template($planet, $p2);
        if ($made === null) {
            return response()->json(['message' => 'That one can\'t be drawn on this planet.'], 422);
        }
        $parsed = PiTemplate::parse($made['body']);
        $template = StoredTemplate::query()->updateOrCreate(
            ['user_id' => (int) auth()->id(), 'fingerprint' => PiTemplate::fingerprint($parsed)],
            ['name' => $made['name'], 'note' => $made['note'], 'body' => $made['body'], 'planet_type_id' => $made['planet_type_id'], 'shared' => false],
        );

        return response()->json(['id' => $template->id, 'message' => 'It\'s in My templates.']);
    }
}
