<?php

declare(strict_types=1);

namespace DevilsRage\Seat\Pi;

use DevilsRage\Seat\Models\PiScan as StoredScan;
use DevilsRage\Seat\Services\JitaPrices;
use Illuminate\Support\Facades\DB;

/**
 * 1 Jan 2027: what a scanned planet could make (P0 → P2, the corp's standard weekly setup), where
 * its two extractors would stand, and the EVE template for it (PiPair).
 *
 * A scan's longitude starts wherever its sky did. Where the corp's own heads show how it lies on
 * EVE's map (to a few degrees), templates are drawn there; else the shape is right and the pilot
 * drags it into place. Either way EVE's own scan has the last word on where the hot spot is.
 */
final class PiSuggest
{
    /** Less than this of a planet seen: the best spot may be on the rest. */
    private const SEEN = 0.8;

    public function __construct(private JitaPrices $prices) {}

    /** @return list<array{id: int, name: string, type: string, raws: list<string>}> planets with at least two raws scanned */
    public function planets(): array
    {
        $scans = StoredScan::query()->where('coverage', '>=', self::SEEN)->orderBy('resource')->get(['planet_id', 'resource'])->groupBy('planet_id')->filter(fn ($s) => $s->count() >= 2);
        $rows = DB::table('mapDenormalize')->whereIn('itemID', $scans->keys()->all())->get(['itemID', 'itemName', 'typeID']);
        $types = DB::table('invTypes')->whereIn('typeID', $rows->pluck('typeID')->unique()->all())->pluck('typeName', 'typeID');
        $out = $rows->map(fn ($r): array => ['id' => (int) $r->itemID, 'name' => (string) $r->itemName, 'type' => self::kind((string) ($types[$r->typeID] ?? '')), 'raws' => $scans[$r->itemID]->pluck('resource')->values()->all()])->all();
        usort($out, fn (array $a, array $b): int => PlanetOrder::compare($a['name'], $b['name']));

        return $out;
    }

    private static function kind(string $typeName): string
    {
        return trim((string) preg_replace('/^Planet \((.*)\)$/', '$1', $typeName));
    }

    /**
     * Every P2 this planet can make on its own from what's been scanned, best first.
     *
     * @return array{planet: array<string, mixed>, placed: bool, options: list<array<string, mixed>>}|null
     */
    public function options(int $planetId): ?array
    {
        $planet = DB::table('mapDenormalize')->where('itemID', $planetId)->where('groupID', 7)->first(['itemID', 'itemName', 'typeID', 'radius']);
        if ($planet === null || (float) $planet->radius <= 0) {
            return null;
        }
        $radiusKm = (float) $planet->radius / 1000;
        $scans = StoredScan::query()->where('planet_id', $planetId)->where('coverage', '>=', self::SEEN)->get();
        $ids = DB::table('invTypes')->whereIn('typeName', $scans->pluck('resource')->all())->pluck('typeID', 'typeName');
        $raws = [];
        $sizes = [];
        foreach ($scans as $scan) {
            $p0 = (int) ($ids[$scan->resource] ?? 0);
            if (! isset(PiLayout::P1_OF[$p0])) {
                continue;
            }
            $heads = [];
            foreach (DB::table('character_planet_extractors')->where('planet_id', $planetId)->where('product_type_id', $p0)->get() as $x) {
                if (isset($x->head_radius) && (float) $x->head_radius > 0) {
                    $sizes[] = (float) $x->head_radius;
                }
                foreach (DB::table('character_planet_heads')->where('character_id', $x->character_id)->where('extractor_id', $x->pin_id)->get(['latitude', 'longitude']) as $h) {
                    $heads[] = [(float) $h->latitude, (float) $h->longitude];
                }
            }
            $past = DB::table('devilsrage_pi_runs')->where('planet_id', $planetId)->where('product_type_id', $p0)->where('install_time', '>=', now()->subDays(180))->get(['latitude', 'longitude'])
                ->map(fn ($r): array => [(float) $r->latitude, (float) $r->longitude])->all();
            $raws[$p0] = ['name' => (string) $scan->resource, 'cells' => PiScan::despeckle($scan->cells), 'heads' => $heads, 'past' => array_merge($heads, $past), 'at' => $scan->updated_at?->getTimestamp()];
        }
        if (count($raws) < 2) {
            return null;
        }
        sort($sizes);
        // What a week's program needs on this planet, as the corp's own extractors have it.
        $headRadius = $sizes === [] ? 0.03 : max(0.012, min(0.055, $sizes[intdiv(count($sizes), 2)]));
        $tie = PiPair::tie(array_map(fn (array $r): array => [$r['cells'], $r['past']], array_values($raws)));
        $placed = $tie !== null && $tie['z'] - $tie['next_z'] >= 1.5;
        // EVE counts longitude the other way round from the scanner (every rocky planet so far).
        $frame = $placed ? $tie : ['shift' => 0, 'mirrored' => true];
        foreach ($raws as &$raw) {
            $raw['spots'] = PiPair::spots(PiPair::inEve($raw['cells'], $frame), $headRadius, $placed ? $raw['heads'] : []);
            unset($raw['cells']);
        }
        unset($raw);

        $p0Of = array_flip(PiLayout::P1_OF);
        $options = [];
        foreach (PiPair::P2_OF as $p2 => [$one, $two]) {
            [$a, $b] = [$p0Of[$one], $p0Of[$two]];
            if (! isset($raws[$a], $raws[$b])) {
                continue;
            }
            $pair = PiPair::best($raws[$a]['spots'], $raws[$b]['spots'], $radiusKm);
            if ($pair === null) {
                continue;
            }
            $options[] = [
                'p2' => $p2, 'p0' => [$a, $b], 'p1' => [$one, $two], 'pair' => $pair,
                'raws' => [$raws[$a]['name'], $raws[$b]['name']],
                'heat' => [round($pair['a']['heat'], 2), round($pair['b']['heat'], 2)],
                'scanned' => min($raws[$a]['at'], $raws[$b]['at']),
                'others' => [(int) round(count($raws[$a]['heads']) / 6), (int) round(count($raws[$b]['heads']) / 6)],
            ];
        }
        $prices = $this->prices->get(array_column($options, 'p2'));
        $names = DB::table('invTypes')->whereIn('typeID', array_column($options, 'p2'))->pluck('typeName', 'typeID');
        foreach ($options as &$o) {
            $price = $prices[$o['p2']] ?? ['buy' => 0, 'sell' => 0];
            $o['name'] = (string) ($names[$o['p2']] ?? 'Type '.$o['p2']);
            $o['price'] = ((float) $price['buy'] + (float) $price['sell']) / 2;
            $o['worth'] = $o['price'] * $o['pair']['score'];
        }
        unset($o);
        usort($options, fn (array $a, array $b): int => $b['worth'] <=> $a['worth']);

        return [
            'planet' => ['id' => $planetId, 'name' => (string) $planet->itemName, 'type_id' => (int) $planet->typeID, 'radius_km' => $radiusKm, 'type' => self::kind((string) DB::table('invTypes')->where('typeID', $planet->typeID)->value('typeName'))],
            'placed' => $placed,
            'options' => $options,
        ];
    }

    /**
     * One of those as an EVE template (the JSON EVE takes), with a name and a note for the pilot.
     *
     * @return array{body: string, name: string, note: string, planet_type_id: int}|null
     */
    public function template(int $planetId, int $p2): ?array
    {
        $all = $this->options($planetId);
        $o = collect($all['options'] ?? [])->firstWhere('p2', $p2);
        if ($o === null) {
            return null;
        }
        $planet = $all['planet'];
        $types = [];
        foreach (['ecu' => 'Extractor Control Unit', 'launchpad' => 'Launchpad', 'storage' => 'Storage Facility', 'basic' => 'Basic Industry Facility', 'advanced' => 'Advanced Industry Facility'] as $key => $building) {
            $types[$key] = (int) DB::table('invTypes')->where('typeName', $planet['type'].' '.$building)->value('typeID');
        }
        if (in_array(0, $types, true)) {
            return null;
        }
        $made = PiPair::layout([
            'planet_type_id' => $planet['type_id'], 'radius_km' => $planet['radius_km'], 'a' => $o['pair']['a'], 'b' => $o['pair']['b'], 'heads' => $o['pair']['heads'],
            'types' => $types, 'p0' => $o['p0'], 'p1' => $o['p1'], 'p2' => $p2, 'comment' => 'DR '.$planet['name'].' '.$o['name'],
        ]);

        return [
            // EVE refuses a template whose numbers lost their decimal point.
            'body' => json_encode($made['template'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'name' => mb_substr($planet['name'].' · '.$o['name'], 0, 80),
            'note' => mb_substr(sprintf('Drawn on the corp\'s scan of %s: %s (heat %.2f, %d heads) and %s (heat %.2f, %d heads), %s km apart. %s Show one of the two in EVE\'s scan while placing it, and shift it until both extractors sit on the hot ground. Needs command center 5.',
                gmdate('j M', (int) $o['scanned']), $o['raws'][0], $o['heat'][0], $o['pair']['heads'][0], $o['raws'][1], $o['heat'][1], $o['pair']['heads'][1], number_format($o['pair']['km']),
                $all['placed'] ? 'Its place on the planet is right to a few degrees.' : 'The scan isn\'t tied to EVE\'s map yet: only the shape is right, so look for the spots first.'), 0, 500),
            'planet_type_id' => $planet['type_id'],
        ];
    }
}
