{{-- Patch 64: advanced PI. Setup options (effort against ISK), the corp planet map with its pair
     finder, and the two-screenshot scan combiner. Included by pi/screen.blade.php. --}}
<style>
  .opt-table td, .opt-table th { padding: 7px 10px; border-top: 1px solid #23232a; vertical-align: top; }
  .opt-table tr.today td { background: #18181d; }
  .opt-table .ocol { text-align: right; white-space: nowrap; }
  .opt-table .best { color: var(--ok); font-weight: 600; }
  .opt-note { color: var(--muted); font-size: 12px; }
  .opt-planets { margin: 0 14px 12px; }
  .opt-planets summary { cursor: pointer; color: var(--muted); font-size: 12px; padding: 4px 0; }
  .sect { display: flex; align-items: center; gap: 8px 14px; flex-wrap: wrap; padding: 12px 16px; border-bottom: 1px solid #23232a; }
  .sect h2 { font-size: 15px; margin: 0; }
  .map-tools { display: flex; gap: 10px 16px; flex-wrap: wrap; align-items: center; padding: 12px 16px; }
  .map-tools select { background: #101014; border: 1px solid var(--line); border-radius: 6px; padding: 5px 8px; }
  .map-wrap { padding: 0 16px 12px; }
  #pi-map { width: 100%; height: auto; background: radial-gradient(ellipse at center, #1c1c24 0%, #111116 100%); border: 1px solid var(--line); border-radius: 10px; display: block; }
  .legend-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; vertical-align: middle; margin-right: 4px; }
  .pairs div { padding: 6px 16px; border-top: 1px solid #23232a; display: flex; gap: 12px; align-items: baseline; flex-wrap: wrap; }
  .pairs b { min-width: 46px; }
</style>

{{-- ============================== Setup options ============================== --}}
<section class="pane" id="pane-options" aria-label="Setup options">
  <div class="card">
    <div class="sect">
      <h2>Setup options</h2>
      <span class="muted small">Your P0 → P2 planets, heads left where they are. Output depends only on how long a program has run
        (measured in game), so restarting more often makes more. ISK at split prices{{ $taxPercent > 0 ? ' after customs tax' : '' }};
        your time counts about {{ \DevilsRage\Seat\Pi\PiOptions::VISIT_MINUTES }} minutes per planet per login.</span>
    </div>
    @if(empty($options['pilots']))
      <p class="muted" style="padding: 12px 16px; margin: 0">No P0 → P2 planets with extractor numbers yet. Once SeAT has seen your colonies (↻ Update now), they show up here.</p>
    @else
      @php
        $optRows = function (array $rows) use ($isk): string {
            $bestKey = null;
            $bestRate = 0.0;
            foreach ($rows as $r) {
                if (($r['extra_isk_per_hour'] ?? 0) > $bestRate) { $bestRate = $r['extra_isk_per_hour']; $bestKey = $r['key']; }
            }
            $html = '';
            foreach ($rows as $r) {
                $rate = $r['extra_isk_per_hour'] === null ? '—' : $isk($r['extra_isk_per_hour']).' / h';
                if ($r['saves_hours'] !== null) {
                    $rate = 'saves '.number_format($r['saves_hours'], 1).' h, costs '.$isk($r['costs_isk']);
                }
                $needs = $r['needs_more'] > 0 ? $r['needs_more'].' planet'.($r['needs_more'] === 1 ? '' : 's').' would make more raw than '.($r['needs_more'] === 1 ? 'its' : 'their').' factories take' : 'fits the factories you have';
                $html .= '<tr class="'.($r['key'] === 'weekly' ? 'today' : '').'">'
                    .'<td><b>'.e($r['title']).'</b><div class="opt-note">'.e($r['note']).'</div></td>'
                    .'<td class="ocol">'.e(number_format($r['logins'], 1)).'</td>'
                    .'<td class="ocol">'.e(number_format($r['effort_hours'], 1)).' h</td>'
                    .'<td class="ocol"><b>'.e($isk($r['isk_week'])).'</b></td>'
                    .'<td class="ocol'.($r['key'] === $bestKey ? ' best' : '').'">'.e($rate).'</td>'
                    .'<td class="small">'.e($needs).'</td></tr>';
            }
            return $html;
        };
        $head = '<tr><th>Option</th><th class="ocol">Logins / week</th><th class="ocol">Your time / week</th><th class="ocol">ISK / week</th><th class="ocol" title="What each extra hour of your time earns compared with logging in weekly">Extra ISK per extra hour</th><th>Factories</th></tr>';
      @endphp
      @if(count($options['pilots']) > 1)
        <div class="sect"><b>All your pilots</b><span class="muted small">{{ array_sum(array_map(fn ($p) => count($p['planets']), $options['pilots'])) }} P0 → P2 planets</span></div>
        <div class="scroll"><table class="opt-table">{!! $head !!}{!! $optRows($options['total']) !!}</table></div>
      @endif
    @endif
  </div>

  @foreach($options['pilots'] ?? [] as $pilot)
    <div class="card">
      <div class="sect"><h2>{{ $pilot['name'] }}</h2><span class="muted small">{{ count($pilot['planets']) }} P0 → P2 planet{{ count($pilot['planets']) === 1 ? '' : 's' }}</span></div>
      <div class="scroll"><table class="opt-table">{!! $head !!}{!! $optRows($pilot['total']) !!}</table></div>
      <details class="opt-planets">
        <summary>Planet by planet: raw per hour, factories needed</summary>
        @foreach($pilot['planets'] as $planet)
          <div style="margin: 8px 0 4px"><b>{{ $planet['name'] }}</b> <span class="muted small">→ {{ $planet['p2'] }}</span></div>
          <table class="opt-table small">
            <tr><th>Option</th><th class="ocol">Raw / h (each line)</th><th class="ocol">P2 / week</th><th class="ocol">Basic / advanced needed</th><th class="ocol">Extra power</th><th class="ocol">Hauled / week</th></tr>
            @foreach($planet['options'] as $o)
              <tr class="{{ $o['key'] === 'weekly' ? 'today' : '' }}">
                <td>{{ $o['title'] }}</td>
                <td class="ocol">{{ implode(' / ', array_map('number_format', $o['raw'])) }}</td>
                <td class="ocol">{{ number_format($o['p2_week']) }} <span class="muted">({{ $isk($o['isk_week']) }})</span></td>
                <td class="ocol">{{ $o['basics'] }} / {{ $o['advanced'] }}</td>
                <td class="ocol {{ $o['extra_mw'] > 0 ? '' : 'muted' }}">{{ $o['extra_mw'] > 0 ? '+'.number_format($o['extra_mw']).' MW' : 'none' }}</td>
                <td class="ocol">{{ number_format($o['m3_week']) }} m³</td>
              </tr>
            @endforeach
          </table>
        @endforeach
        <p class="muted small">Extra power is for the factories only; a level 5 command center has 19,000 MW and a weekly P0 → P2 setup leaves about 400 MW spare, so a shorter routine usually means fewer heads or exporting the extra raw instead. Shorter programs have smaller heads that can sit tighter on a hotspot, which often adds more than shown.</p>
      </details>
    </div>
  @endforeach
</section>

