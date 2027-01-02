<!doctype html>
{{-- Patch 50: the app's PI screen (works in a browser too). --}}
@php
  $kindLabel = ['restart' => 'Restart', 'balance' => 'Balance', 'move' => 'Move heads', 'submit' => 'Submit once', 'haul' => 'Haul', 'launch' => 'Launch', 'pile' => 'Piling up', 'drain' => 'Running low', 'timer' => 'Same timer', 'align' => 'Line up', 'route' => 'Route'];
  $kindClass = ['restart' => 'bad', 'balance' => 'warn', 'move' => 'warn', 'submit' => 'muted', 'haul' => 'info', 'launch' => 'info', 'pile' => 'warn', 'drain' => 'warn', 'timer' => 'info', 'align' => 'info', 'route' => 'bad'];
  $isk = function (float $v): string {
      $a = abs($v);
      return match (true) {
          $a >= 1e9 => number_format($v / 1e9, 2).' b',
          $a >= 1e6 => number_format($v / 1e6, 1).' m',
          $a >= 1e3 => number_format($v / 1e3, 0).' k',
          default => number_format($v, 0),
      };
  };
  $valueTitle = fn (array $v, int $days = 1): string => 'Buy '.$isk($v['buy'] * $days).' · split '.$isk($v['split'] * $days).' · sell '.$isk($v['sell'] * $days).' ISK'
      .(isset($v['other_split']) ? ' · '.$otherHub.' split '.$isk($v['other_split'] * $days) : '')
      .(! empty($v['tax']) ? ' (after '.$isk($v['tax'] * $days).' customs tax)' : '');
  $trainTime = function (int $seconds): string {
      $d = intdiv($seconds, 86400);
      $h = intdiv($seconds % 86400, 3600);
      return $d > 0 ? $d.' d'.($h ? ' '.$h.' h' : '') : max(1, $h).' h';
  };
  $skillText = function (array $sk) use ($isk, $trainTime): string {
      if ($sk['ready']) {
          return 'Skills ready';
      }
      $what = [];
      foreach ($sk['missing'] as $name => $level) {
          $what[] = $name.' '.$level;
      }
      return 'Needs '.implode(', ', $what).': '.$sk['injectors'].' injector'.($sk['injectors'] === 1 ? '' : 's').' ('.$isk($sk['isk']).' ISK, about '.number_format($sk['plex']).' PLEX) or '.$trainTime($sk['seconds']).' of training';
  };
  $meterColor = fn (int $pct): string => $pct >= 90 ? '#d6454c' : ($pct >= 70 ? '#e0a43a' : '#4f8f5c');
  $statusLabel = ['stopped' => ['Stopped', 'bad'], 'soon' => ['Stops soon', 'warn'], 'ok' => ['Running', 'ok'], 'factory' => ['Factories only', 'muted']];
  $setup = function (array $info): string {
      $p = $info['planet'];
      $parts = [ucfirst($p['type']).' · CC '.$p['level']];
      $from = implode(' + ', $info['extracted']);
      $to = $info['making'] ? implode(', ', $info['making']['names']).' (P'.$info['making']['tier'].')' : '';
      if ($from !== '' && $to !== '') {
          $parts[] = $from.' → '.$to;
      } elseif ($from !== '') {
          $parts[] = $from;
      } elseif ($to !== '') {
          $parts[] = $to;
      }
      return implode(' · ', $parts);
  };
  $factories = function (array $counts): string {
      $out = [];
      foreach (['basic' => 'basic', 'advanced' => 'advanced', 'hightech' => 'high-tech'] as $k => $label) {
          if ($counts[$k] > 0) {
              $out[] = $counts[$k].' '.$label;
          }
      }
      return $out === [] ? 'none' : implode(', ', $out);
  };
  $storeLabel = ['launchpad' => 'Launchpad', 'storage facility' => 'Storage', 'command center' => 'Command center'];
  $storeTitle = function (array $store): string {
      $lines = [number_format($store['used']).' of '.number_format($store['capacity']).' m³'];
      foreach (array_slice($store['contents'], 0, 8) as $c) {
          $lines[] = $c['name'].': '.number_format($c['amount']);
      }
      if ($store['contents'] === []) {
          $lines[] = 'Empty';
      }
      return implode("\n", $lines);
  };
  $templateLine = function (array $t): string {
      $parts = [];
      $heads = array_map(fn (array $e): string => $e['heads'].' heads', $t['extractors']);
      if ($heads !== []) {
          $parts[] = count($heads).' '.(count($heads) === 1 ? 'extractor' : 'extractors').' ('.implode(', ', $heads).')';
      }
      foreach (['basic' => 'basic', 'advanced' => 'advanced', 'hightech' => 'high-tech'] as $k => $label) {
          if ($t['factories'][$k] > 0) {
              $parts[] = $t['factories'][$k].' '.$label;
          }
      }
      if ($t['storage']['launchpad'] > 0) {
          $parts[] = $t['storage']['launchpad'].' '.($t['storage']['launchpad'] === 1 ? 'launchpad' : 'launchpads');
      }
      if ($t['storage']['storage'] > 0) {
          $parts[] = $t['storage']['storage'].' storage';
      }
      return implode(' · ', $parts);
  };
  $templatePlanets = collect($templates['corp'])->pluck('summary.planet')->unique()->sort()->values()->all();
  $planetCount = 0;
  $stoppedCount = 0;
  $soonCount = 0;
  foreach ($colonies as $c) {
      foreach ($c['planets'] as $info) {
          $planetCount++;
          $stoppedCount += $info['status'] === 'stopped' ? 1 : 0;
          $soonCount += $info['status'] === 'soon' ? 1 : 0;
      }
  }
  $firstDue = null;
  foreach ($run['characters'] as $c) {
      foreach ($c['visits'] as $v) {
          $t = $v['planet']['next_stop'];
          if ($t !== null && $t > $now && ($firstDue === null || $t < $firstDue['time'])) {
              $firstDue = ['time' => $t, 'planet' => $v['planet']['planet']['name']];
          }
      }
  }
  $stepCount = 0;
  foreach ($run['characters'] as $c) {
      foreach ($c['visits'] as $v) {
          $stepCount += count($v['steps']);
      }
      $stepCount += $c['timer'] ? 1 : 0;
  }
@endphp
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>PI · Devil's Rage</title>
<style>
  :root { --bg:#0d0d10; --card:#16161a; --card2:#1b1b20; --line:#2a2a30; --text:#e2e2e8; --muted:#8f8f98;
          --red:#b3262a; --red-hi:#d6242c; --ok:#5fcf7a; --warn:#f0b44c; --bad:#f28a8f; --info:#8ec0f5; }
  * { box-sizing: border-box; }
  html, body { margin: 0; min-height: 100%; }
  body { background: var(--bg); color: var(--text); font: 13.5px/1.45 "Segoe UI", system-ui, sans-serif; }
  a { color: #ff8a8f; }
  button, select, input { font: inherit; color: inherit; }
  .wrap { max-width: 1120px; margin: 0 auto; padding: 18px 20px 40px; }
  .top { display: flex; align-items: center; gap: 10px 16px; flex-wrap: wrap; margin-bottom: 16px; }
  .top h1 { font-size: 20px; font-weight: 600; margin: 0; }
  .tabs { display: flex; gap: 6px; flex-wrap: wrap; }
  .tabs button { background: var(--card); border: 1px solid var(--line); border-radius: 999px; padding: 5px 13px; cursor: pointer; color: #c8c8d0; }
  #pi-update { background: var(--card); border: 1px solid var(--line); border-radius: 999px; padding: 4px 11px; cursor: pointer; color: #c8c8d0; margin-left: 8px; }
  #pi-update:disabled { opacity: .5; cursor: default; }
  .tabs button.on { border-color: var(--red-hi); background: #2a0f12; color: #fff; }
  .tabs a.hub { background: var(--card); border: 1px solid var(--line); border-radius: 999px; padding: 3px 10px; color: #c8c8d0; text-decoration: none; font-size: 12px; }
  .tabs a.hub.on { border-color: var(--red-hi); background: #2a0f12; color: #fff; }
  input[type=number] { background: #101014; border: 1px solid var(--line); border-radius: 6px; padding: 5px 8px; width: 90px; }
  .grow { flex: 1; }
  .muted { color: var(--muted); }
  .small { font-size: 12px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; }
  .pane { display: none; flex-direction: column; gap: 14px; }
  .pane.on { display: flex; }
  .hero { padding: 16px 18px; display: flex; flex-wrap: wrap; align-items: center; gap: 12px 24px; }
  .hero .label { color: var(--muted); font-size: 11.5px; letter-spacing: .4px; text-transform: uppercase; }
  .hero .big { font-size: 22px; font-weight: 600; }
  .btn { background: transparent; border: 1px solid #3a3a44; border-radius: 8px; padding: 6px 11px; cursor: pointer; white-space: nowrap; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; }
  .btn:hover { border-color: #5a5a66; }
  .btn.p { background: var(--red); border-color: var(--red-hi); color: #fff; font-weight: 600; padding: 9px 15px; }
  .btn.p:hover { background: var(--red-hi); }
  .btn.sm { padding: 3px 9px; font-size: 12px; }
  .btn svg { width: 16px; height: 16px; stroke: currentColor; fill: none; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
  .char .head { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; padding: 11px 16px; border-bottom: 1px solid #23232a; background: #18181d; border-radius: 12px 12px 0 0; }
  .num { width: 22px; height: 22px; border-radius: 50%; background: #2a0f12; border: 1px solid #6b1a1f; color: #ffb3b6; display: inline-flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 600; }
  .pic { width: 28px; height: 28px; border-radius: 4px; background: #26262c; }
  .char .head b { font-size: 16px; font-weight: 600; }
  .planet { padding: 12px 16px; border-top: 1px solid #202027; display: flex; flex-direction: column; gap: 9px; }
  .planet:first-of-type { border-top: 0; }
  .ptitle { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; }
  .ptitle b { font-size: 15px; font-weight: 600; }
  .step { display: flex; gap: 12px; align-items: flex-start; }
  .tag { flex: none; width: 92px; text-align: center; font-size: 10.5px; font-weight: 700; letter-spacing: .4px; text-transform: uppercase; padding: 2px 0; border-radius: 6px; border: 1px solid; }
  .tag.bad { color: var(--bad); background: #2a0f12; border-color: #6b1a1f; }
  .tag.warn { color: var(--warn); background: #2a1a07; border-color: #6b4310; }
  .tag.info { color: var(--info); background: #0f1a2a; border-color: #24426b; }
  .tag.muted { color: #c4c4cc; background: #1d1d22; border-color: #34343c; }
  .step .t { font-weight: 600; }
  .step .w { color: #b8b8c0; font-size: 12.5px; }
  .lines { display: grid; grid-template-columns: minmax(120px, 170px) minmax(80px, 1fr) minmax(120px, 170px); gap: 5px 10px; align-items: center; margin-top: 7px; font-size: 12px; max-width: 640px; }
  .meter { height: 8px; background: #26262d; border-radius: 4px; position: relative; overflow: visible; }
  .meter > i { position: absolute; left: 0; top: 0; bottom: 0; border-radius: 4px; }
  .meter > s { position: absolute; top: -3px; bottom: -3px; width: 2px; background: #e6e6ea; }
  .clear { border-style: dashed; background: #121216; padding: 11px 16px; display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: center; }
  .chip { font-size: 11px; font-weight: 600; padding: 1px 8px; border-radius: 999px; border: 1px solid; white-space: nowrap; }
  .chip.ok { color: var(--ok); background: #122016; border-color: #24502d; }
  .chip.warn { color: var(--warn); background: #2a1a07; border-color: #6b4310; }
  .chip.bad { color: var(--bad); background: #2a0f12; border-color: #6b1a1f; }
  .chip.muted { color: #c4c4cc; background: #1d1d22; border-color: #34343c; }
  .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; }
  .stat { padding: 12px 14px; }
  .money .money-row { display: flex; gap: 14px; padding: 10px 16px; border-top: 1px solid var(--line); align-items: baseline; }
  .money .money-gain { min-width: 120px; color: var(--ok); white-space: nowrap; }
  .stat .label { color: var(--muted); font-size: 11.5px; letter-spacing: .4px; text-transform: uppercase; }
  .stat .v { font-size: 24px; font-weight: 600; }
  .scroll { overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; color: var(--muted); font-weight: 500; font-size: 12px; padding: 8px 10px; }
  td b { white-space: nowrap; }
  td { padding: 9px 10px; border-top: 1px solid #202027; vertical-align: top; }
  th:first-child, td:first-child { padding-left: 16px; }
  .two { display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-start; }
  .two > .wide { flex: 999 1 540px; min-width: 0; }
  .two > .side { flex: 1 1 300px; min-width: 0; }
  .sect { padding: 11px 16px; border-bottom: 1px solid #23232a; display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: baseline; }
  .sect h2 { margin: 0; font-size: 15px; font-weight: 600; }
  .form { padding: 16px 18px; display: flex; flex-direction: column; gap: 12px; }
  .opt { display: flex; gap: 10px; align-items: flex-start; cursor: pointer; }
  .opt input { accent-color: var(--red-hi); width: 16px; height: 16px; margin-top: 3px; }
  .opt b { font-weight: 600; display: block; }
  select { background: #101014; border: 1px solid var(--line); border-radius: 6px; padding: 5px 8px; }
  .toast { color: var(--ok); font-size: 12px; }
  .note { font-size: 12px; color: var(--muted); max-width: 860px; margin: 0; }
  .stores { display: flex; flex-direction: column; gap: 4px; min-width: 150px; }
  .store { display: grid; grid-template-columns: 112px 54px auto; gap: 7px; align-items: center; font-size: 12.5px; white-space: nowrap; cursor: default; }
  .store .meter { height: 6px; }
  .store > span:first-child { overflow: hidden; text-overflow: ellipsis; }
  .tpl { padding: 13px 16px; display: flex; flex-direction: column; gap: 6px; border-top: 1px solid #202027; }
  .tpl:first-of-type { border-top: 0; }
  .tpl .row { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; }
  .tpl .row b { font-size: 15px; font-weight: 600; }
  .tpl .acts { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
  textarea, input[type=text] { background: #101014; border: 1px solid var(--line); border-radius: 6px; padding: 6px 8px; width: 100%; }
  textarea { min-height: 84px; font: 12px/1.4 ui-monospace, Consolas, monospace; resize: vertical; }
  .fields { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
  @media (max-width: 640px) { .fields { grid-template-columns: 1fr; } }
  .person { border-top: 1px solid #202027; }
  .person summary { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; padding: 10px 16px; cursor: pointer; }
  .person summary b { font-weight: 600; }
  .corpgroup { padding: 4px 0 8px; }
  .corpgroup > div { padding: 4px 16px; }
  .corpgroup td { padding: 5px 10px; }
  [hidden] { display: none !important; }
  @media (max-width: 640px) { .tag { width: 76px; } .lines { grid-template-columns: 1fr; } }
  /* 24 Dec (Tsa: dropdowns were grey on white, hard to read): every select and its list dark. */
  select, select option { background: #101014; color: #e2e2e8; color-scheme: dark; }
  select:disabled { color: #8a8a92; }
</style>
</head>
<body>
@include('devilsrage::partials.view-as', ['viewAs' => $viewAs ?? []])
<div class="wrap">
  <div class="top">
    <h1>Planetary Interaction</h1>
    <nav class="tabs" aria-label="PI views">
      <button type="button" data-tab="login" class="app-only" hidden title="Log a character in through the EVE launcher (desktop app only)">▶ Log in</button>
      <button type="button" data-tab="run">PI run</button>
      <button type="button" data-tab="colonies">My colonies</button>
      <button type="button" data-tab="templates">Templates</button>
      <button type="button" data-tab="options" title="Your P0 → P2 planets restarted every 2 weeks, weekly, every 4 or 2 days, or daily: ISK against logins">Setup options</button>
      <button type="button" data-tab="history" title="A planet's scans over time: how its hot spots drained and grew back">Scan history</button>
      <button type="button" class="app-only scan-open" hidden title="Spin a planet in EVE; the app maps its resources for the corp (desktop app only)">🌐 Planet scan</button>
      @if($leader)<button type="button" data-tab="corp">Corp overview</button>@endif
      <button type="button" data-tab="alerts">Alerts</button>
    </nav>
    <span class="grow"></span>
    <nav class="tabs" aria-label="Prices from">
      @foreach($hubs as $key => $hubName)
        <a class="hub {{ $hub === $key ? 'on' : '' }}" href="?hub={{ $key }}" data-hub title="Worth at {{ $hubName }} prices">{{ ucfirst($key) }}</a>
      @endforeach
    </nav>
    @if($checked)
      <span class="muted small" title="SeAT updates each character's colonies from EVE on its own schedule">SeAT checked EVE <span data-ts="{{ $checked }}" data-fmt="ago"></span></span>
    @endif
    {{-- Patch 53: ask EVE for your colonies now --}}
    <button type="button" id="pi-update" class="small" title="Ask EVE for all your characters' colonies now (EVE refreshes them about every 10 minutes; storage only changes when a colony is opened in game)">↻ Update now</button>
    <span id="pi-update-said" class="muted small"></span>
  </div>

  {{-- ============================== PI run ============================== --}}
  <section class="pane" id="pane-run" aria-label="PI run">
    {{-- 24 Dec: 550 things on one page was daunting: the short run (only the restarts) comes first. --}}
    @php
      $runVisits = collect($run['characters'])->flatMap(fn ($c) => $c['visits']);
      $restartVisits = $runVisits->filter(fn ($v) => collect($v['steps'])->contains('kind', 'restart'))->count();
      $restartPilots = collect($run['characters'])->filter(fn ($c) => collect($c['visits'])->contains(fn ($v) => collect($v['steps'])->contains('kind', 'restart')))->count();
    @endphp
    <style>
      #pane-run.quick .step:not([data-kind="restart"]), #pane-run.quick .planet:not([data-restart]), #pane-run.quick .char:not([data-restart]), #pane-run.quick .w, #pane-run.quick .full-only { display: none !important; }
      #pane-run:not(.quick) .quick-only { display: none !important; }
      #pane-run.quick .planet { display: flex; align-items: center; gap: 12px; padding-top: 6px; padding-bottom: 6px; }
      #pane-run.quick .planet .ptitle { flex: 1; margin: 0; }
      #pane-run.quick .planet .step { margin: 0; }
    </style>
    @if($planetCount === 0)
      <div class="card hero">
        <div>
          <div class="big">No colonies found</div>
          <div class="muted">None of your characters on SeAT has PI colonies yet, or SeAT hasn't fetched them. SeAT needs each character logged in with full access (Your accounts shows which).</div>
        </div>
      </div>
    @elseif($run['characters'] === [])
      <div class="card hero">
        <div class="grow">
          <div class="label">Your next PI run</div>
          <div class="big">Nothing to do right now</div>
          @if($run['next_stop'])
            <div class="muted">The next extractor stops <span data-ts="{{ $run['next_stop'] }}" data-fmt="rel"></span> (<span data-ts="{{ $run['next_stop'] }}" data-fmt="clock"></span>). It shows up here a day before.</div>
          @endif
        </div>
      </div>
      @include('devilsrage::pi.money')
    @else
      <div class="card hero">
        <div class="grow">
          <div class="label">Your next PI run</div>
          <div class="big quick-only">Restart {{ $restartVisits }} {{ $restartVisits === 1 ? 'planet' : 'planets' }} on {{ $restartPilots }} {{ $restartPilots === 1 ? 'character' : 'characters' }}</div>
          <div class="muted quick-only">That's the whole job: open the planet, Restart Extraction, next. Everything else can wait.</div>
          <div class="big full-only">{{ $stepCount }} {{ $stepCount === 1 ? 'thing' : 'things' }} on {{ count($run['characters']) }} {{ count($run['characters']) === 1 ? 'character' : 'characters' }} · about {{ $run['minutes'] }} min</div>
          @if(! empty($run['next_reset']))
            <div class="muted small">Restarted now, everyone here next stops around <span data-ts="{{ $run['next_reset'] }}" data-fmt="clock"></span>: that's your next reset.</div>
          @endif
          @if($firstDue)
            <div class="muted">Do it before <span data-ts="{{ $firstDue['time'] }}" data-fmt="clock"></span> ({{ $firstDue['planet'] }} stops <span data-ts="{{ $firstDue['time'] }}" data-fmt="rel"></span>).</div>
          @else
            <div class="muted">Something has already stopped, so the sooner the better.</div>
          @endif
        </div>
        <button type="button" class="btn" id="run-mode" data-restarts="{{ $restartVisits }}" title="The short run lists only the extractors to restart. Everything adds moving heads, balancing, hauling and routes.">Show everything</button>
        <button type="button" class="btn p" id="parsec" hidden title="Opens Parsec on this PC and connects to your EVE computer. You still do everything in EVE yourself.">
          <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg>Connect to my EVE PC (Parsec)
        </button>
      </div>

      <div class="full-only">@include('devilsrage::pi.money')</div>

      @foreach($run['characters'] as $i => $c)
        <section class="card char" @if(collect($c['visits'])->contains(fn ($v) => collect($v['steps'])->contains('kind', 'restart'))) data-restart @endif>
          <div class="head">
            <span class="num">{{ $i + 1 }}</span>
            <img class="pic" src="https://images.evetech.net/characters/{{ $c['character_id'] }}/portrait?size=64" alt="">
            <b>Log in {{ $c['name'] }}</b>@if(! empty($c['align'])) <span class="chip muted" title="Not due yet, but it would stop well before your next reset">early, to line up</span>@endif
            <span class="grow"></span>
            <span class="muted small full-only">{{ count($c['visits']) }} {{ count($c['visits']) === 1 ? 'planet' : 'planets' }} · about {{ $c['minutes'] }} min</span>
          </div>
          @foreach($c['visits'] as $v)
            @php
              $info = $v['planet'];
            @endphp
            <div class="planet" @if(collect($v['steps'])->contains('kind', 'restart')) data-restart @endif>
              <div class="ptitle">
                <b>{{ $info['planet']['name'] }}</b>
                <span class="muted small">{{ $setup($info) }}</span>
                <span class="grow"></span>
                <button type="button" class="btn sm" data-copy="{{ $info['planet']['name'] }}">Copy planet name</button>
              </div>
              @foreach($v['steps'] as $step)
                <div class="step" data-kind="{{ $step['kind'] }}">
                  <span class="tag {{ $kindClass[$step['kind']] ?? 'muted' }}">{{ $kindLabel[$step['kind']] ?? $step['kind'] }}</span>
                  <div class="grow">
                    <div class="t">{{ $step['title'] }}</div>
                    <div class="w">
                      @if($step['time_word'] === 'stopped')Stopped <span data-ts="{{ $step['time'] }}" data-fmt="ago"></span>.
                      @elseif($step['time_word'] === 'stops')Stops <span data-ts="{{ $step['time'] }}" data-fmt="rel"></span> (<span data-ts="{{ $step['time'] }}" data-fmt="clock"></span>).
                      @endif
                      {{ $step['why'] }}
                      @if($step['time_word'] === 'best') Earlier program from <span data-ts="{{ $step['time'] }}" data-fmt="date"></span>.@endif
                    </div>
                    @if($step['kind'] === 'balance' && $info['balance'])
                      <div class="lines">
                        @foreach($info['balance']['lines'] as $name => $line)
                          <span>{{ $name }} · {{ $line['heads'] }} heads</span>
                          <div class="meter" title="{{ $line['percent'] }}% of what its factories use"><i style="width: {{ min(100, round($line['percent'] / 1.5)) }}%; background: {{ $line['percent'] >= 100 ? '#4f8f5c' : '#e0a43a' }}"></i><s style="left: {{ round(100 / 1.5) }}%"></s></div>
                          <span class="muted">{{ number_format($line['per_hour']) }} / h of {{ number_format($line['need']) }} needed</span>
                        @endforeach
                      </div>
                    @endif
                  </div>
                </div>
              @endforeach
            </div>
          @endforeach
          @if($c['timer'])
            <div class="planet">
              <div class="step">
                <span class="tag info">{{ $kindLabel['timer'] }}</span>
                <div class="grow"><div class="t">{{ $c['timer']['title'] }}</div><div class="w">{{ $c['timer']['why'] }}</div></div>
              </div>
            </div>
          @endif
        </section>
      @endforeach
    @endif

    <script>
      (() => {
        const pane = document.getElementById('pane-run'), button = document.getElementById('run-mode');
        if (!button) return;
        const read = () => { try { return localStorage.getItem('dr.pi.run'); } catch (e) { return null; } };
        const show = (quick) => { pane.classList.toggle('quick', quick); button.textContent = quick ? 'Show everything' : 'Just the restarts'; };
        // Nothing to restart: the short run would be empty.
        if (+button.dataset.restarts === 0) { button.hidden = true; return; }
        show(read() !== 'full');
        button.addEventListener('click', () => {
          const quick = !pane.classList.contains('quick');
          show(quick);
          try { localStorage.setItem('dr.pi.run', quick ? 'quick' : 'full'); } catch (e) {}
        });
      })();
    </script>

    @foreach($run['clear'] as $c)
      <div class="card clear">
        <b>{{ $c['name'] }}</b>
        <span class="small" style="color: var(--ok)">Nothing to do.
          @if($c['next_stop']) {{ $c['planets'] === 1 ? 'Its planet runs' : 'All '.$c['planets'].' planets run' }} until <span data-ts="{{ $c['next_stop'] }}" data-fmt="clock"></span>.@endif
        </span>
        @if(($c['align']['kind'] ?? null) === 'later')<span class="small muted">Stops about {{ $c['align']['hours'] }} h before your next reset: leave it and restart it with the others then.</span>@endif
      </div>
    @endforeach

    @if($planetCount > 0)
      <p class="note full-only">Extractor stop times come straight from EVE. "Balance" compares each raw line with what its basic factories use (3,000 every 30 minutes each) and only appears when a factory line goes short. "Move heads" compares with earlier programs on the same spot, which we start recording now, so it needs a restart or two before it can say anything. "Piling up" / "Running low" watch the raw storage between extractor and factories (compared with the time before the colony was opened). "Launch" means the launchpad fits in the customs office, so no hauler is needed. Storage is as of the last time the planet was opened in game.</p>
    @endif
  </section>

  {{-- ============================== My colonies ============================== --}}
  <section class="pane" id="pane-colonies" aria-label="My colonies">
    <div class="stats">
      <div class="card stat"><div class="label">Colonies</div><div class="v">{{ $planetCount }}</div><div class="muted small">on {{ count($colonies) }} {{ count($colonies) === 1 ? 'character' : 'characters' }}</div></div>
      <div class="card stat" style="border-color: {{ $stoppedCount ? '#6b1a1f' : 'var(--line)' }}"><div class="label">Stopped now</div><div class="v">{{ $stoppedCount }}</div></div>
      <div class="card stat" style="border-color: {{ $soonCount ? '#6b4310' : 'var(--line)' }}"><div class="label">Stops within 24 h</div><div class="v">{{ $soonCount }}</div></div>
      <div class="card stat" title="{{ $valueTitle($totals, 7) }} per week"><div class="label">Worth per day (split)</div><div class="v">{{ $isk($totals['split']) }}</div><div class="muted small">buy {{ $isk($totals['buy']) }} · sell {{ $isk($totals['sell']) }} · week {{ $isk($totals['split'] * 7) }}</div><div class="muted small">{{ $otherHub }}: {{ $isk($totals['other_split']) }}@if($taxPercent > 0) · after {{ rtrim(rtrim(number_format($taxPercent, 2), '0'), '.') }}% tax @endif</div></div>
      <div class="card stat" title="30 days at today's split prices"><div class="label">Per month (split)</div><div class="v">{{ $isk($totals['split'] * 30) }}</div><div class="muted small">fully fed {{ $isk($totals['potential'] * 30) }}@if($totals['potential'] > $totals['split'] * 1.01) · <span style="color: var(--ok)">+{{ $isk(($totals['potential'] - $totals['split']) * 30) }}</span>@endif</div><div class="muted small">a year {{ $isk($totals['split'] * 365) }}</div></div>
      <div class="card stat"><div class="label">Waiting to move</div><div class="v">{{ number_format($totals['pad'] + $totals['customs']) }} m³</div><div class="muted small">launchpads {{ number_format($totals['pad']) }} · customs offices {{ number_format($totals['customs']) }}</div></div>
    </div>
    @foreach($colonies as $c)
      <section class="card">
        <div class="sect">
          <h2>{{ $c['name'] }}</h2>
          <span class="muted small">{{ count($c['planets']) }}@if($c['slots']) of {{ $c['slots'] }}@endif colonies</span>
          @php $sk = $skillRows[$c['character_id']] ?? null; @endphp
          @if($sk && ! $sk['ready'])<span class="chip warn" title="{{ $skillText($sk) }}">Below CC 5 / 5 planets</span>@endif
          <span class="grow"></span>
          @php
            $t = $c['totals'];
            $free = $t['customs_capacity'] - $t['customs'];
          @endphp
          <span class="small" title="{{ $valueTitle($t) }} per day; {{ $valueTitle($t, 7) }} per week"><b>{{ $isk($t['split']) }}</b> <span class="muted">ISK / day split · {{ $isk($t['split'] * 7) }} / week · {{ $isk($t['split'] * 30) }} / month</span>@if($t['potential'] > $t['split'] * 1.02) <span class="muted" title="With every factory fully fed (fresh spots, balanced heads)">· full {{ $isk($t['potential'] * 30) }}</span>@endif</span>
          <span class="small" title="Launchpads {{ number_format($t['pad']) }} m³, customs offices {{ number_format($t['customs']) }} of {{ number_format($t['customs_capacity']) }} m³">
            @if($t['pad'] > 0 && $t['pad'] <= $free)<span class="chip ok">Just launch</span> <span class="muted">{{ number_format($t['pad']) }} m³ fits the customs offices</span>
            @elseif($t['pad'] > 0)<span class="chip warn">Haul</span> <span class="muted">{{ number_format($t['pad'] + $t['customs']) }} m³ waiting, customs offices nearly full</span>
            @else<span class="muted">Customs offices {{ number_format($t['customs']) }} m³</span>@endif
          </span>
        </div>
        <div class="scroll">
          <table>
            <thead><tr><th scope="col">Planet</th><th scope="col">Extractors</th><th scope="col">Making</th><th scope="col">Factories</th><th scope="col">Storage</th><th scope="col">Customs office</th><th scope="col">Worth / day</th><th scope="col">Last opened in game</th><th scope="col"><span hidden>Copy</span></th></tr></thead>
            <tbody>
              @foreach($c['planets'] as $info)
                <tr>
                  <td><b>{{ $info['planet']['name'] }}</b><div class="muted small">{{ ucfirst($info['planet']['type']) }} · CC {{ $info['planet']['level'] }}</div></td>
                  <td>
                    <span class="chip {{ $statusLabel[$info['status']][1] }}">{{ $statusLabel[$info['status']][0] }}</span>
                    <div class="small" style="margin-top: 3px">
                      @if($info['stopped_since'])Stopped <span data-ts="{{ $info['stopped_since'] }}" data-fmt="ago"></span>
                      @elseif($info['not_running'] > 0)No program running
                      @elseif($info['next_stop'])Stops <span data-ts="{{ $info['next_stop'] }}" data-fmt="rel"></span>
                      @endif
                    </div>
                    @if($info['extracted'])<div class="muted small">{{ implode(' + ', $info['extracted']) }}</div>@endif
                  </td>
                  <td>{{ $info['making'] ? implode(', ', $info['making']['names']).' (P'.$info['making']['tier'].')' : '—' }}
                    @if(count($info['steps']) > 1 || ($info['steps'] && $info['steps'][0]['kind'] !== 'restart'))
                      <div class="small" style="color: var(--warn); margin-top: 3px">{{ collect($info['steps'])->where('kind', '!=', 'restart')->pluck('title')->implode('; ') }}</div>
                    @endif
                  </td>
                  <td>{{ $factories($info['factory_counts']) }}
                    @php $rc = $info['routes'] ?? null; @endphp
                    @if($rc && $rc['stuck'] !== [])<div class="small" style="color: var(--bad)" title="Raw sitting in a storage with no route out">route missing</div>
                    @elseif($rc && $rc['wanted'] > 0 && $rc['missing'] !== [])<div class="small muted" title="Any-input rule: every storage and launchpad routes every input to every factory using it. Routes cost nothing.">any-input {{ $rc['wanted'] - count($rc['missing']) }}/{{ $rc['wanted'] }}</div>
                    @elseif($rc && $rc['wanted'] > 0)<div class="small" style="color: var(--ok)" title="Every storage and launchpad routes every input to every factory using it">any-input ✓</div>@endif
                  </td>
                  <td>
                    @if($info['stores'])
                      <div class="stores">
                        @foreach($info['stores'] as $store)
                          @php $pct = (int) round($store['fill'] * 100); @endphp
                          @php
                            $raw = $store['kind'] === 'storage facility' ? collect($store['contents'])->firstWhere('tier', 0) : null;
                            $buffer = $raw ? ($info['buffers'][$raw['name']] ?? null) : null;
                          @endphp
                          <div class="store" title="{{ $storeTitle($store) }}">
                            <span>{{ $raw ? $raw['name'] : ($storeLabel[$store['kind']] ?? ucfirst($store['kind'])) }}</span>
                            <div class="meter"><i style="width: {{ min(100, $pct) }}%; background: {{ $meterColor($pct) }}"></i></div>
                            <span>{{ $pct }}%@if($buffer && $buffer['per_hour'] !== null && $buffer['per_hour'] !== 0)
                                <span style="color: {{ $buffer['per_hour'] > 0 ? 'var(--warn)' : 'var(--bad)' }}" title="Since the time before it was opened">{{ $buffer['per_hour'] > 0 ? '▲' : '▼' }} {{ number_format(abs($buffer['per_hour'])) }}/h</span>@endif</span>
                          </div>
                        @endforeach
                      </div>
                    @else — @endif
                  </td>
                  <td>
                    @if($info['customs'])
                      @php $cpct = (int) round(100 * $info['customs']['used'] / $info['customs']['capacity']); @endphp
                      <div class="store" title="{{ $storeTitle($info['customs']) }}">
                        <span>{{ number_format($info['customs']['used']) }} m³</span>
                        <div class="meter"><i style="width: {{ min(100, $cpct) }}%; background: {{ $meterColor($cpct) }}"></i></div>
                        <span>{{ $cpct }}%</span>
                      </div>
                    @else <span class="muted">—</span> @endif
                  </td>
                  <td style="white-space: nowrap" title="{{ $valueTitle($info['value'])."\n".collect($info['value']['items'])->map(fn (array $item): string => number_format($item['per_day']).' '.$item['name'].' / day')->implode("\n") }}">
                    @if(! empty($info['value']['feed']))
                      @php $feed = $info['value']['feed']; @endphp
                      <span title="Makes {{ $isk($feed['gross']) }} a day; the goods it uses would sell for {{ $isk($feed['cost']) }}.{{ "\n" }}{{ collect($feed['items'])->map(fn (array $i): string => $i['name'].': needs '.number_format($i['need_week']).' / week, your characters make '.number_format($i['made_week']))->implode("\n") }}">{{ $isk($info['value']['split']) }}</span>
                      <div class="small {{ $feed['fed'] < 0.95 ? '' : 'muted' }}" style="{{ $feed['fed'] < 0.95 ? 'color: var(--warn)' : '' }}">factory · fed {{ (int) round($feed['fed'] * 100) }}% by your P2</div>
                      <div class="small muted">adds on top of the P2 it uses</div>
                    @elseif($info['value']['split'] > 0){{ $isk($info['value']['split']) }}@if($info['supply'] !== null && $info['supply'] < 0.995)<div class="small" style="color: var(--warn)">{{ (int) round($info['supply'] * 100) }}% (short raw)</div><div class="small muted" title="With its factories fully fed">full {{ $isk($info['value']['potential']) }}</div>@endif
                    @else <span class="muted">—</span> @endif
                  </td>
                  <td class="muted">@if($info['planet']['last_update'])<span data-ts="{{ $info['planet']['last_update'] }}" data-fmt="ago"></span>@else — @endif</td>
                  <td style="text-align: right"><button type="button" class="btn sm" data-copy="{{ $info['planet']['name'] }}">Copy name</button></td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </section>
    @endforeach
    @php
      $idle = array_filter($skillRows, fn (array $r, $id): bool => $r['colonies'] === 0 && ! isset($alphaIds[$id]), ARRAY_FILTER_USE_BOTH);
      $alphas = array_filter($skillRows, fn (array $r, $id): bool => isset($alphaIds[$id]), ARRAY_FILTER_USE_BOTH);
    @endphp
    @if($idle !== [])
      <section class="card">
        <div class="sect"><h2>Characters not doing PI</h2><span class="muted small">what it takes to start (Command Center Upgrades 5, five planets), and what they'd add at your colonies' average of {{ $isk($perColony) }} a planet a day</span></div>
        <div class="scroll"><table>
          <thead><tr><th scope="col">Character</th><th scope="col">Skills</th><th scope="col" style="text-align: right">Could add / month</th><th scope="col" style="text-align: right; padding-right: 16px">Injectors pay back in</th></tr></thead>
          <tbody>
            @foreach($idle as $r)
              <tr>
                <td><b>{{ $r['name'] }}</b></td>
                <td class="small" style="color: {{ $r['ready'] ? 'var(--ok)' : 'var(--warn)' }}">{{ $skillText($r) }}</td>
                <td style="text-align: right; white-space: nowrap">{{ $r['per_day'] > 0 ? $isk($r['per_day'] * 30) : '—' }}</td>
                <td style="text-align: right; padding-right: 16px; white-space: nowrap" class="muted">{{ $r['payback_days'] !== null ? (int) ceil($r['payback_days']).' days' : ($r['ready'] ? 'nothing to buy' : '—') }}</td>
              </tr>
            @endforeach
          </tbody>
        </table></div>
      </section>
    @endif
    @if($alphas !== [])
      <section class="card">
        <div class="sect"><h2>On Alpha accounts</h2><span class="muted small">Alpha characters can't do PI. As Omega, each could run its planets at your average of {{ $isk($perColony) }} a planet a day. An account counts as Omega when Your accounts has an Omega date ahead (or a subscription), or one of its characters runs a colony.</span></div>
        <div class="scroll"><table>
          <thead><tr><th scope="col">Character</th><th scope="col">Skills</th><th scope="col" style="text-align: right; padding-right: 16px">As Omega could add / month</th></tr></thead>
          <tbody>
            @foreach($alphas as $r)
              <tr>
                <td><b>{{ $r['name'] }}</b></td>
                <td class="small muted">{{ $r['planets_after'] ?? 0 }} planets with its skills{{ $r['ready'] ? '' : ' · '.$skillText($r) }}</td>
                <td style="text-align: right; padding-right: 16px; white-space: nowrap">{{ ($r['planets_after'] ?? 0) > 0 ? $isk(($r['planets_after'] ?? 0) * $perColony * 30) : '—' }}</td>
              </tr>
            @endforeach
          </tbody>
        </table></div>
      </section>
    @endif
    <p class="note">Stop times are exact. Storage and factory numbers are only as fresh as "last opened in game": EVE shares them when the colony is opened. Hover a bar to see what's in it. ▲ / ▼ is how a raw buffer changed per hour between the last two times the colony was opened. Customs office stock comes from your assets (SeAT refreshes them about hourly) and is matched to a planet by what's in it; each holds {{ number_format(\DevilsRage\Seat\Pi\PiData::CUSTOMS_CAPACITY) }} m³. Worth is the top product at {{ $priceSource }} prices (switch hubs at the top; hover shows the other), held back when a raw line is short, after {{ rtrim(rtrim(number_format($taxPercent, 2), '0'), '.') }}% customs tax on exporting it.</p>
  </section>

  {{-- ============================== Templates (Patch 59) ============================== --}}
  <section class="pane" id="pane-templates" aria-label="Templates">
    <section class="card form">
      <div><h2 style="margin: 0; font-size: 16px; font-weight: 600">Add a template</h2>
        <div class="muted small">In EVE, open the colony, then Templates, and copy it to the clipboard. Paste it here (or pick a saved .json file).</div></div>
      <textarea id="tpl-body" spellcheck="false" placeholder='{"CmdCtrLv": 5, "Cmt": "…", "P": [ … ] }' aria-label="Template from EVE"></textarea>
      <div class="fields">
        <label class="small">Name <span class="muted">(empty = named from what it makes)</span><input type="text" id="tpl-name" maxlength="80"></label>
        <label class="small">Note <span class="muted">(optional, e.g. "standard P0→P2, 6 heads each")</span><input type="text" id="tpl-note" maxlength="500"></label>
      </div>
      <div style="display: flex; gap: 10px 14px; align-items: center; flex-wrap: wrap">
        <button type="button" class="btn p" id="tpl-save">Save template</button>
        <label class="btn">Choose file…<input type="file" id="tpl-file" accept=".json,application/json,text/plain" hidden></label>
        <label class="opt" style="align-items: center"><input type="checkbox" id="tpl-shared" checked><span>Share with everyone on our SeAT</span></label>
        <span class="toast" id="tpl-toast" role="status"></span>
      </div>
    </section>

    {{-- 1 Jan: P0 → P2 drawn on the corp's planet scans. --}}
    <section class="card" id="sug" hidden>
      <div class="sect"><h2>From the corp's scans</h2><span class="grow"></span>
        <select id="sug-planet" aria-label="Planet"><option value="">Pick a planet…</option></select></div>
      <p class="muted small" id="sug-note" style="margin: 0; padding: 10px 16px">The weekly P0 → P2 setup (12 heads, 4 basic, 2 advanced), its extractors on the two hottest spots one setup can reach.</p>
      <div id="sug-list"></div>
      <div class="toast" id="sug-toast" role="status" style="padding: 0 16px 10px"></div>
    </section>

    @foreach(['mine' => 'My templates', 'corp' => 'Shared by others'] as $list => $heading)
      <section class="card" id="tpl-{{ $list }}">
        <div class="sect">
          <h2>{{ $heading }}</h2>
          <span class="muted small">{{ count($templates[$list]) }}</span>
          @if($list === 'corp' && count($templatePlanets) > 1)
            <span class="grow"></span>
            <select id="tpl-planet" aria-label="Planet type">
              <option value="">All planet types</option>
              @foreach($templatePlanets as $planet)<option>{{ $planet }}</option>@endforeach
            </select>
          @endif
        </div>
        @forelse($templates[$list] as $t)
          @php $sum = $t['summary']; @endphp
          <div class="tpl" data-planet="{{ $sum['planet'] }}" data-id="{{ $t['id'] }}">
            <div class="row">
              <b class="tpl-name">{{ $t['name'] }}</b>
              <span class="chip muted">{{ $sum['planet'] }} · CC {{ $sum['level'] }}</span>
              @if(($sum['routes']['wanted'] ?? 0) > 0)
                @if($sum['routes']['missing'] === 0)<span class="chip ok" title="Every storage and launchpad routes every input to every factory using it: works whichever storage an extractor or import goes to">Any-input routes</span>
                @else<span class="chip warn" title="Any-input rule: every storage and launchpad routes every input to every factory using it. Routes cost nothing.">{{ $sum['routes']['missing'] }} {{ $sum['routes']['missing'] === 1 ? 'route' : 'routes' }} short of any-input</span>@endif
              @endif
              @if($list === 'corp')<span class="muted small">by {{ $t['by'] }}</span>@endif
              @if($list === 'mine' && ! $t['shared'])<span class="chip muted">Only you</span>@endif
            </div>
            <div class="small">
              @if($sum['raw'] !== [] && $sum['makes'] !== []){{ implode(' + ', $sum['raw']) }} → {{ implode(', ', $sum['makes']) }} (P{{ $sum['tier'] }})
              @elseif($sum['makes'] !== []){{ implode(', ', $sum['makes']) }} (P{{ $sum['tier'] }})
              @elseif($sum['raw'] !== []){{ implode(' + ', $sum['raw']) }} (raw)
              @endif
            </div>
            <div class="muted small">{{ $templateLine($sum) }}</div>
            @if($t['note'])<div class="small tpl-note">{{ $t['note'] }}</div>@endif
            @if($sum['comment'] !== '')<div class="muted small">In EVE: “{{ $sum['comment'] }}”</div>@endif
            <div class="acts">
              <button type="button" class="btn sm" data-copy-tpl="{{ $t['id'] }}" title="Copies it so EVE can import it">Copy for EVE</button>
              <button type="button" class="btn sm app-only" hidden data-eve-tpl="{{ $t['id'] }}" title="Puts it in EVE's own Templates list (Documents\EVE\PlanetaryInteractionTemplates); the app takes it out again after one cycle">▶ Into EVE</button>
              <button type="button" class="btn sm" data-download-tpl="{{ $t['id'] }}">Download</button>
              @if($list === 'mine')
                <button type="button" class="btn sm" data-edit-tpl="{{ $t['id'] }}">Edit name / note</button>
                <label class="small" style="display: inline-flex; gap: 5px; align-items: center"><input type="checkbox" data-share-tpl="{{ $t['id'] }}" @checked($t['shared'])> Shared</label>
              @endif
              @if($t['can_delete'])<button type="button" class="btn sm" data-delete-tpl="{{ $t['id'] }}">Delete</button>@endif
            </div>
            @if($list === 'mine')
              <div class="fields" data-editor="{{ $t['id'] }}" hidden>
                <label class="small">Name<input type="text" maxlength="80" value="{{ $t['name'] }}" data-field="name"></label>
                <label class="small">Note<input type="text" maxlength="500" value="{{ $t['note'] }}" data-field="note"></label>
                <div><button type="button" class="btn sm" data-save-tpl="{{ $t['id'] }}">Save</button></div>
              </div>
            @endif
            <script type="application/json" data-body="{{ $t['id'] }}">{!! json_encode(['body' => $t['body'], 'name' => $t['name'], 'note' => $t['note']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
          </div>
        @empty
          <div class="tpl muted">{{ $list === 'mine' ? 'None yet. Paste one above.' : 'Nobody has shared one yet.' }}</div>
        @endforelse
      </section>
    @endforeach
    <p class="note">A template only fits the planet type it was made on, and needs the same command center level. Copy for EVE, then import it from EVE's Templates window on the colony. In the desktop app, ▶ Into EVE puts it straight into EVE's Templates list, named with the date; the app takes the ones it put there out again after one cycle (8 days). <button type="button" class="btn sm app-only" hidden id="eve-tpl-clear">Take them out now</button> <span class="muted small" id="eve-tpl-said"></span></p>
  </section>

  {{-- ============================== Corp overview ============================== --}}
  @if($leader && $corp)
    <section class="pane" id="pane-corp" aria-label="Corp overview">
      <div class="stats">
        <div class="card stat"><div class="label">Pilots doing PI</div><div class="v">{{ $corp['pilots'] }}</div><div class="muted small">{{ $corp['characters'] }} of their {{ $corp['members'] }} characters, alts included</div></div>
        <div class="card stat"><div class="label">Colonies</div><div class="v">{{ $corp['colonies'] }}</div></div>
        <div class="card stat" style="border-color: {{ $corp['stopped'] ? '#6b1a1f' : 'var(--line)' }}"><div class="label">Stopped now</div><div class="v">{{ $corp['stopped'] }}</div><div class="muted small">{{ $corp['soon'] }} more within 24 h</div></div>
        <div class="card stat"><div class="label">Unused colony slots</div><div class="v">{{ $corp['unused'] }}</div><div class="muted small">on characters already doing PI</div></div>
        <div class="card stat" title="{{ $valueTitle($corp['value'], 7) }} per week"><div class="label">Corp PI per day (split)</div><div class="v">{{ $isk($corp['value']['split']) }}</div><div class="muted small">buy {{ $isk($corp['value']['buy']) }} · sell {{ $isk($corp['value']['sell']) }} · week {{ $isk($corp['value']['split'] * 7) }}</div><div class="muted small">month {{ $isk($corp['value']['split'] * 30) }} · year {{ $isk($corp['value']['split'] * 365) }}</div></div>
      </div>
      <div class="two">
        <section class="card wide">
          <div class="sect"><h2>Needs attention</h2><span class="muted small">stopped, or stopping within 24 h</span></div>
          <div class="scroll">
            <table>
              <thead><tr><th scope="col">Pilot</th><th scope="col">Planet</th><th scope="col">What</th><th scope="col">Last opened</th></tr></thead>
              <tbody>
                @forelse($corp['attention'] as $row)
                  <tr>
                    <td><b>{{ $row['pilot'] }}</b><div class="muted small">{{ $row['character'] }}</div></td>
                    <td>{{ $row['planet'] }}</td>
                    <td>@if($row['status'] === 'stopped')<span class="chip bad">Stopped</span>@if($row['time']) <span data-ts="{{ $row['time'] }}" data-fmt="ago"></span>@endif
                        @else<span class="chip warn">Soon</span> <span data-ts="{{ $row['time'] }}" data-fmt="rel"></span>@endif</td>
                    <td class="muted">@if($row['last_update'])<span data-ts="{{ $row['last_update'] }}" data-fmt="ago"></span>@endif</td>
                  </tr>
                @empty
                  <tr><td colspan="4" class="muted">Everything is running.</td></tr>
                @endforelse
              </tbody>
            </table>
          </div>
        </section>
        <div class="side" style="display: flex; flex-direction: column; gap: 14px">
          <section class="card">
            <div class="sect"><h2>What the corp makes</h2><span class="muted small">per day, from running colonies</span></div>
            <table>
              <thead><tr><th scope="col">Product</th><th scope="col">Tier</th><th scope="col" style="text-align: right">Per day</th><th scope="col" style="text-align: right; padding-right: 16px">ISK / day</th></tr></thead>
              <tbody>
                @forelse($corp['products'] as $name => $p)
                  <tr><td>{{ $name }}</td><td class="muted">{{ $p['tier'] === 0 ? 'Raw' : 'P'.$p['tier'] }}</td><td style="text-align: right; font-variant-numeric: tabular-nums">{{ number_format($p['per_day']) }}</td><td style="text-align: right; padding-right: 16px; font-variant-numeric: tabular-nums" title="{{ $valueTitle($p) }}">{{ $isk($p['split']) }}</td></tr>
                @empty
                  <tr><td colspan="4" class="muted">Nothing yet.</td></tr>
                @endforelse
              </tbody>
            </table>
          </section>
          <section class="card">
            <div class="sect"><h2>Busiest systems</h2></div>
            <table><tbody>
              @foreach($corp['systems'] as $s)
                <tr><td>{{ $s['name'] }}</td><td style="text-align: right; padding-right: 16px">{{ $s['count'] }} colonies</td></tr>
              @endforeach
            </tbody></table>
          </section>
        </div>
      </div>
      {{-- Patch 59: every member and all their characters (alts in other or NPC corps too), by person, then corp. --}}
      <section class="card">
        <div class="sect"><h2>By pilot</h2><span class="muted small">every character on SeAT of each member, grouped by corporation · worth per day, split</span></div>
        @foreach($corp['people'] as $person)
          <details class="person" @if($person['stopped'] > 0) open @endif>
            <summary>
              <b>{{ $person['name'] }}</b>
              @if($person['main'] !== $person['name'])<span class="muted small">{{ $person['main'] }}</span>@endif
              <span class="muted small">{{ $person['pi_characters'] }} of {{ $person['characters'] }} characters do PI · {{ $person['colonies'] }} colonies</span>
              @if($person['stopped'] > 0)<span class="chip bad">{{ $person['stopped'] }} stopped</span>@endif
              @if($person['soon'] > 0)<span class="chip warn">{{ $person['soon'] }} soon</span>@endif
              <span class="grow"></span>
              @if($person['could_add'] > 0)<span class="muted small" title="With every character on Command Center Upgrades 5 and five planets">could add {{ $isk($person['could_add'] * 30) }} / month</span>@endif
              <b>{{ $isk($person['split']) }}</b>
            </summary>
            @foreach($person['corps'] as $group)
              <div class="corpgroup">
                <div class="small"><b>{{ $group['name'] }}</b>@if($group['main']) <span class="chip muted">our corp</span>@endif <span class="muted">{{ count($group['characters']) }}</span></div>
                <table>
                  <tbody>
                    @foreach($group['characters'] as $row)
                      <tr>
                        <td>{{ $row['name'] }}</td>
                        <td class="muted">@if($row['colonies'] > 0){{ $row['colonies'] }}@if($row['slots']) of {{ $row['slots'] }}@endif colonies @else no PI @if($row['slots'])({{ $row['slots'] }} slots)@endif @endif</td>
                        <td>
                          @if($row['stopped'] > 0)<span class="chip bad">{{ $row['stopped'] }} stopped</span> <span class="muted small"><span data-ts="{{ $row['stopped_since'] }}" data-fmt="ago"></span></span>
                          @elseif($row['next_stop'])<span class="chip {{ $row['soon'] > 0 ? 'warn' : 'ok' }}">Runs</span> <span class="muted small">until <span data-ts="{{ $row['next_stop'] }}" data-fmt="clock"></span></span>
                          @elseif($row['colonies'] > 0)<span class="chip muted">No extractors</span>
                          @endif
                        </td>
                        <td class="small">@if($row['skill'] && ! $row['skill']['ready'])<span style="color: var(--warn)" title="{{ $skillText($row['skill']) }}">{{ $row['skill']['injectors'] }} inj · {{ $isk($row['skill']['isk']) }}</span>@if($row['skill']['per_day'] > 0) <span class="muted">+{{ $isk($row['skill']['per_day'] * 30) }}/mo</span>@endif
                          @elseif($row['skill'] && $row['skill']['per_day'] > 0)<span class="muted" title="{{ $row['skill']['extra_planets'] }} more planets">+{{ $isk($row['skill']['per_day'] * 30) }}/mo free</span>@endif</td>
                        <td style="text-align: right; padding-right: 16px; font-variant-numeric: tabular-nums">@if($row['split'] > 0){{ $isk($row['split']) }}@endif</td>
                      </tr>
                    @endforeach
                  </tbody>
                </table>
              </div>
            @endforeach
          </details>
        @endforeach
      </section>
      <section class="card form" style="max-width: 720px">
        <div><h2 style="margin: 0; font-size: 16px; font-weight: 600">Customs tax</h2>
          <div class="muted small">The tax on our customs offices. Every worth figure takes it off (EVE taxes PI on a fixed value per tier, not the market price: P2 is 7,200 ISK a unit, so 5% costs 360 ISK per P2 exported).</div></div>
        <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap">
          <label class="small" style="display: inline-flex; gap: 8px; align-items: center"><input type="number" id="tax" min="0" max="100" step="0.5" value="{{ $taxPercent }}"> %</label>
          <button type="button" class="btn" id="tax-save">Save</button>
          <span class="toast" id="tax-toast" role="status"></span>
        </div>
      </section>
      <p class="note">Everyone with a character in our corp, and all their characters on SeAT (alts in other or NPC corps included; only directors see this). Factory output assumes the factories run all the time, held back when a raw line is short; a planet with only factories counts while it was opened in game in the last 8 days. Worth at {{ $priceSource }} prices, after {{ rtrim(rtrim(number_format($taxPercent, 2), '0'), '.') }}% customs tax.</p>
    </section>
  @endif

  {{-- ============================== Alerts ============================== --}}
@include('devilsrage::pi.advanced')
@include('devilsrage::pi.history')

  <section class="pane" id="pane-alerts" aria-label="Alerts">
    <section class="card form" style="max-width: 720px">
      <div><h2 style="margin: 0; font-size: 16px; font-weight: 600">How often may we bother you?</h2>
        <div class="muted small">A Discord DM from the corp bot. Off unless you pick it, and never more than one a day.</div></div>
      <label class="opt"><input type="radio" name="mode" value="never" @checked($alerts['mode'] === 'never')><span><b>Never</b><span class="muted small">Just check this screen when you like.</span></span></label>
      <label class="opt"><input type="radio" name="mode" value="due" @checked($alerts['mode'] === 'due')><span><b>On the day a PI run is due</b><span class="muted small">One message with the whole list.</span></span></label>
      <label class="opt"><input type="radio" name="mode" value="stopped" @checked($alerts['mode'] === 'stopped')><span><b>Only when something has already stopped</b><span class="muted small">The quietest choice.</span></span></label>
      <label style="display: flex; align-items: center; gap: 8px">Send it at
        <select id="hour">
          @for($h = 0; $h < 24; $h++)
            <option value="{{ $h }}" @selected($alerts['hour'] === $h)>{{ str_pad((string) $h, 2, '0', STR_PAD_LEFT) }}:00</option>
          @endfor
        </select>
        <span class="muted small">your time (<span id="tzname"></span>)</span>
      </label>
      <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap">
        <button type="button" class="btn p" id="save">Save</button>
        <button type="button" class="btn" id="test" @disabled(! $hasDiscord)>Send me a test now</button>
        <span class="toast" id="toast" role="status"></span>
      </div>
      @unless($hasDiscord)
        <div class="small" style="color: var(--warn)">Your SeAT isn't linked to Discord yet, so DMs can't reach you. Link it in SeAT under Connector → Identities.</div>
      @endunless
    </section>
    <p class="note">The desktop app's Parsec button: Settings in the app → Parsec. It only opens Parsec on this PC; you still do everything in EVE yourself.</p>
  </section>

  {{-- ============================== Log in (desktop app) ============================== --}}
  <style>
    #pane-login .login-char { background: #16161a; color: #e6e6ea; border: 1px solid #2c2c33; border-radius: 7px; padding: 4px 10px; font: inherit; font-size: 13px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
    #pane-login .login-char:hover { border-color: #d6242c; }
    #pane-login .login-char:disabled { opacity: .45; cursor: default; }
    #pane-login .login-char .dot { width: 8px; height: 8px; border-radius: 50%; background: #3a3a44; }
    #pane-login .login-char.on .dot { background: #4ad36a; }
    #pane-login .login-char.on { border-color: #2f5f2f; }
    #pane-login .login-char.space .where { color: #e8c25a; }
    #pane-login .login-char.armed { border-color: #e8c25a; background: #2a2210; }
    #pane-login .where { color: #8a8a92; font-size: 12px; }
  </style>
  <section class="pane" id="pane-login" aria-label="Log in">
    {{-- 17 Dec (Tsa): who's due goes in through your PI launch groups (each row with the profile the
         group gives it); anyone due who's in no PI group logs in on its own, with its account's own
         profile. The launcher's account settings are never changed. --}}
    <div class="card" id="pi-plan-card" data-due='@json(array_column($run['characters'], 'name'))'>
      <div style="display:flex;gap:10px;align-items:baseline;flex-wrap:wrap"><b>Who's due for PI</b><span class="muted small" id="pi-plan-said">Working out which launch groups bring them in…</span></div>
      <div id="pi-plan" style="display:flex;flex-direction:column;gap:8px;margin-top:8px"></div>
      <p class="muted small" style="margin-bottom:0">Launch groups whose name starts with PI (PI, pi2, PI 3 …) are used, in the launcher's order, as Peepshow last read them (Read every account) and as Your accounts has them. Anyone due who's in none of them logs in on their own with their account's own client profile.</p>
    </div>
    <div class="card">
      <p class="muted small" style="margin-top:0">Logs a character straight in through the EVE launcher (it must be open and signed in): Peepshow opens the account in the launcher and holds on the character's portrait (Quick launch). Each account starts with its own client profile (the launcher's account setting; never changed here). Docked / in space is SeAT's last ESI location: a character in space asks first.</p>
      <div id="login-said" class="small" style="min-height:1.4em"></div>
      @foreach($loginAccounts as $acct)
        <div class="login-acct" style="display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;padding:6px 0;border-bottom:1px solid #222228">
          <b style="min-width:7em">{{ $acct['nickname'] }}</b>
          @foreach($acct['characters'] as $c)
            <button type="button" class="login-char {{ $c['online'] ? 'on' : '' }} {{ $c['docked'] === false ? 'space' : '' }}" data-account="{{ $acct['launcher_user_id'] }}" data-name="{{ $c['name'] }}" data-space="{{ $c['docked'] === false ? ($c['system'] ?: 'space') : '' }}" title="{{ $c['online'] ? 'Logged in now · ' : '' }}{{ $c['docked'] === null ? 'Location unknown' : ($c['docked'] ? 'Docked' : 'In space') }}{{ $c['system'] ? ' · '.$c['system'] : '' }}"><span class="dot"></span>{{ $c['name'] }} <span class="where">{{ $c['docked'] === null ? '' : ($c['docked'] ? '⚓' : '🚀 '.$c['system']) }}</span></button>
          @endforeach
        </div>
      @endforeach
    </div>
  </section>
</div>

<script>
(() => {
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const app = window.__DEVILS_RAGE_APP__ || null;

  // Tabs (remembered in the address, so Reload stays put).
  const tabs = [...document.querySelectorAll('[data-tab]')];
  const show = (name) => {
    if (!document.getElementById('pane-' + name)) name = 'run';
    tabs.forEach((b) => b.classList.toggle('on', b.dataset.tab === name));
    document.querySelectorAll('.pane').forEach((p) => p.classList.toggle('on', p.id === 'pane-' + name));
  };
  tabs.forEach((b) => b.addEventListener('click', () => { history.replaceState(null, '', '#' + b.dataset.tab); show(b.dataset.tab); }));
  show(location.hash.slice(1) || 'run');

  // 30 Nov: the Log in tab, only in the desktop app (it asks the app, which drives the launcher).
  if (app) {
    document.querySelectorAll('.app-only').forEach((el) => { el.hidden = false; });
    show(location.hash.slice(1) || 'run');
    const said = document.getElementById('login-said');
    window.addEventListener('devils-rage-app:played', (e) => {
      const text = (e.detail && e.detail.said) || '';
      if (said) said.textContent = text;
      const ps = document.getElementById('pi-plan-said');
      if (ps && e.detail && e.detail.group) ps.textContent = text;
    });
    // 17 Dec: the PI log in plan (the app knows the launcher's groups and who's in game).
    const planCard = document.getElementById('pi-plan-card');
    const due = planCard ? JSON.parse(planCard.dataset.due || '[]') : [];
    const planSaid = document.getElementById('pi-plan-said');
    const planHost = document.getElementById('pi-plan');
    const esc = (t) => String(t).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const askPlan = () => {
      if (!due.length) { planSaid.textContent = 'Nobody is due right now.'; return; }
      try { window.open('https://dr-app.invalid/pi-login-plan?' + due.map((n) => 'due=' + encodeURIComponent(n)).join('&'), '_blank'); } catch (err) {}
    };
    window.addEventListener('devils-rage-app:pi-plan', (e) => {
      const plan = e.detail || {};
      const away = new Map((plan.away || []).map(([n, w]) => [n.toLowerCase(), w]));
      // 24 Dec: Alpha accounts (from the last launcher read): no PI, and no logging in beside others.
      const alpha = new Map((plan.alpha || []).map(([n, a]) => [n.toLowerCase(), a]));
      const alphaOf = (names) => names.filter((n) => alpha.has(n.toLowerCase()));
      const awayOf = (names) => names.filter((n) => away.has(n.toLowerCase()));
      const chip = (n, extra) => '<span class="chip' + (away.has(n.toLowerCase()) ? ' bad' : ' muted') + '"' + (away.has(n.toLowerCase()) ? ' title="In space: ' + esc(away.get(n.toLowerCase())) + '"' : '') + '>' + (away.has(n.toLowerCase()) ? '🚀 ' : '') + esc(n) + (alpha.has(n.toLowerCase()) ? ' <b style="color:#e8c25a" title="Account ' + esc(alpha.get(n.toLowerCase())) + ' is Alpha: no PI, and while it is logged in none of your other clients can log in">α Alpha</b>' : '') + (extra || '') + '</span>';
      planHost.innerHTML = '';
      const groups = plan.groups || [], alone = plan.alone || [];
      if (!groups.length && !alone.length) {
        planSaid.textContent = (plan.in_game || []).length ? 'Everyone due is already in game.' : 'Nobody to log in.';
      } else {
        planSaid.textContent = (groups.length ? groups.length + ' launch group' + (groups.length === 1 ? '' : 's') : '') + (groups.length && alone.length ? ' and ' : '') + (alone.length ? alone.length + ' on ' + (alone.length === 1 ? 'its' : 'their') + ' own' : '') + '.' + ((plan.pi_groups || []).length ? '' : ' (No launch group named PI… found.)');
      }
      for (const g of groups) {
        const row = document.createElement('div');
        row.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px;align-items:center';
        const risky = awayOf([...g.due, ...g.also]);
        const alphas = alphaOf([...g.due, ...g.also]);
        row.innerHTML = '<button type="button" class="login-char">▶ Launch ' + esc(g.name) + '</button> due: ' + g.due.map((n) => chip(n)).join(' ')
          + (g.also.length ? ' <span class="muted small">also logs in:</span> ' + g.also.map((n) => chip(n)).join(' ') : '')
          + (g.in_game.length ? ' <span class="muted small">already in game: ' + g.in_game.map(esc).join(', ') + '</span>' : '');
        const b = row.querySelector('button');
        b.addEventListener('click', () => {
          if ((risky.length || alphas.length) && !b.classList.contains('armed')) {
            b.classList.add('armed');
            const alphaText = alphas.length ? '⚠ ' + alphas.map((n) => n + ' (' + alpha.get(n.toLowerCase()) + ')').join(', ') + ': Alpha, so no PI. If it gets in first, NOBODY else in the group can log in. Take it out of ' + g.name + ' in the EVE launcher first. ' : '';
            if (!risky.length) { planSaid.textContent = alphaText + 'Click again to launch ' + g.name + ' anyway.'; setTimeout(() => b.classList.remove('armed'), 6000); return; }
            planSaid.textContent = alphaText + '⚠ ' + g.name + ' logs in ' + risky.map((n) => n + ' (' + away.get(n.toLowerCase()) + ')').join(', ') + ': IN SPACE as SeAT last saw. Click again to launch it anyway.';
            setTimeout(() => b.classList.remove('armed'), 6000);
            return;
          }
          b.classList.remove('armed');
          planSaid.textContent = 'Starting ' + g.name + ' in the EVE launcher…';
          try { window.open('https://dr-app.invalid/pi-launch-group?name=' + encodeURIComponent(g.name), '_blank'); } catch (err) {}
        });
        planHost.appendChild(row);
      }
      if (alone.length) {
        const row = document.createElement('div');
        row.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px;align-items:center';
        row.innerHTML = '<span class="muted small">On their own (their account\'s own profile):</span>';
        for (const a of alone) {
          const own = [...document.querySelectorAll('#pane-login .login-char[data-name]')].find((x) => x.dataset.name.toLowerCase() === a.name.toLowerCase());
          const b = document.createElement('button');
          b.type = 'button';
          b.className = 'login-char';
          b.innerHTML = (away.has(a.name.toLowerCase()) ? '🚀 ' : '▶ ') + esc(a.name);
          if (!own) { b.disabled = true; b.title = 'Not in Your accounts'; }
          else b.addEventListener('click', () => own.click());
          row.appendChild(b);
        }
        planHost.appendChild(row);
      }
      if ((plan.in_game || []).length) {
        const row = document.createElement('div');
        row.className = 'muted small';
        row.textContent = 'Already in game: ' + plan.in_game.join(', ');
        planHost.appendChild(row);
      }
    });
    askPlan();
    document.querySelector('[data-tab="login"]').addEventListener('click', askPlan);
    // 7 Dec (Tsa): the app's planet scanner opens from here (its Home tile moved into this page).
    document.querySelectorAll('.scan-open').forEach((b) => b.addEventListener('click', () => {
      try { window.open('https://dr-app.invalid/planet-scan', '_blank'); } catch (err) {}
    }));
    document.querySelectorAll('.login-char').forEach((b) => b.addEventListener('click', () => {
      // 30 Nov: a character in space asks on the button itself: click again within 6 s.
      const space = b.dataset.space;
      if (space && !b.classList.contains('armed')) {
        b.classList.add('armed');
        if (said) said.textContent = '⚠ ' + b.dataset.name + ' is IN SPACE (' + space + ', SeAT\'s last ESI location). Click it again to log it in anyway.';
        setTimeout(() => b.classList.remove('armed'), 6000);
        return;
      }
      b.classList.remove('armed');
      if (said) said.textContent = 'Logging in ' + b.dataset.name + '…';
      try { window.open('https://dr-app.invalid/play-character?account=' + encodeURIComponent(b.dataset.account) + '&character=' + encodeURIComponent(b.dataset.name), '_blank'); } catch (err) {}
    }));
  }

  // Times in your own time zone, kept fresh.
  const dur = (s) => {
    s = Math.abs(s);
    const m = Math.round(s / 60);
    if (m < 60) return m + ' min';
    const h = Math.floor(m / 60), mm = m % 60;
    if (h < 48) return h + ' h' + (mm && h < 10 ? ' ' + mm + ' m' : '');
    const d = Math.floor(h / 24), hh = h % 24;
    return d + ' d' + (hh ? ' ' + hh + ' h' : '');
  };
  const fmt = (el) => {
    const ts = Number(el.dataset.ts) * 1000, diff = (ts - Date.now()) / 1000, when = new Date(ts);
    switch (el.dataset.fmt) {
      case 'rel': el.textContent = diff >= 0 ? 'in ' + dur(diff) : dur(diff) + ' ago'; break;
      case 'ago': el.textContent = diff > 0 ? 'in ' + dur(diff) : dur(diff) + ' ago'; break;
      case 'date': el.textContent = when.toLocaleDateString([], { day: 'numeric', month: 'short' }); break;
      default: {
        const sameDay = when.toDateString() === new Date().toDateString();
        const time = when.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        el.textContent = sameDay ? time + ' today' : when.toLocaleDateString([], { weekday: 'short' }) + ' ' + time;
      }
    }
  };
  const tick = () => document.querySelectorAll('[data-ts]').forEach(fmt);
  tick();
  setInterval(tick, 30000);

  // Copy a planet name (paste it in EVE's search).
  document.querySelectorAll('[data-copy]').forEach((b) => b.addEventListener('click', async () => {
    const was = b.textContent;
    try { await navigator.clipboard.writeText(b.dataset.copy); b.textContent = 'Copied'; }
    catch (e) { b.textContent = 'Copy failed'; }
    setTimeout(() => { b.textContent = was; }, 1400);
  }));

  // Parsec: only in the desktop app (it starts Parsec on this PC).
  const parsec = document.getElementById('parsec');
  if (parsec && app && app.parsec) {
    parsec.hidden = false;
    parsec.addEventListener('click', () => { try { window.open('https://dr-app.invalid/parsec', '_blank'); } catch (e) {} });
  }

  // Alerts.
  const tz = (Intl.DateTimeFormat().resolvedOptions().timeZone) || null;
  document.getElementById('tzname').textContent = tz || 'UTC';
  const toast = (text, bad) => { const t = document.getElementById('toast'); t.textContent = text; t.style.color = bad ? 'var(--bad)' : 'var(--ok)'; };
  const post = (url, body) => fetch(url, {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
    body: JSON.stringify(body || {}),
  });
  document.getElementById('save').addEventListener('click', async () => {
    const mode = (document.querySelector('input[name="mode"]:checked') || {}).value || 'never';
    const r = await post(@json(route('devilsrage.pi.alerts')), { mode, hour: Number(document.getElementById('hour').value), timezone: tz }).catch(() => null);
    toast(r && r.ok ? (mode === 'never' ? 'Saved. No messages.' : 'Saved.') : 'Could not save, try again.', !(r && r.ok));
  });
  // Patch 53: Update now.
  const update = document.getElementById('pi-update');
  update.addEventListener('click', async () => {
    update.disabled = true;
    const r = await post(@json(route('devilsrage.pi.update'))).catch(() => null);
    const j = r && r.ok ? await r.json().catch(() => ({})) : {};
    document.getElementById('pi-update-said').textContent = j.message || 'Could not ask EVE, try again.';
    setTimeout(() => { update.disabled = false; }, 5000);
  });
  // Patch 59: price hub (keeps the tab you're on) and the customs tax.
  document.querySelectorAll('a[data-hub]').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); location.href = a.getAttribute('href') + location.hash; }));
  const taxSave = document.getElementById('tax-save');
  if (taxSave) taxSave.addEventListener('click', async () => {
    const r = await post(@json(route('devilsrage.pi.tax')), { percent: Number(document.getElementById('tax').value) }).catch(() => null);
    const t = document.getElementById('tax-toast');
    if (r && r.ok) { t.textContent = 'Saved.'; setTimeout(() => location.reload(), 500); } else { t.textContent = 'Use 0 to 100.'; t.style.color = 'var(--bad)'; }
  });
  // Patch 59: templates.
  const tplToast = (text, bad) => { const t = document.getElementById('tpl-toast'); t.textContent = text; t.style.color = bad ? 'var(--bad)' : 'var(--ok)'; };
  const tplData = (id) => JSON.parse(document.querySelector('[data-body="' + id + '"]').textContent);
  const tplUrl = (id, suffix) => @json(route('devilsrage.pi.templates.update', ['template' => 0])).replace(/\/0$/, '/' + id) + (suffix || '');
  const reloadOn = (tab) => { history.replaceState(null, '', '#' + tab); location.reload(); };
  // 1 Jan: from the corp's scans.
  (() => {
    const box = document.getElementById('sug'), sel = document.getElementById('sug-planet'), list = document.getElementById('sug-list'), toast = document.getElementById('sug-toast');
    const base = @json(route('devilsrage.pi.suggest'));
    const node = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };
    const say = (text, bad) => { toast.textContent = text || ''; toast.style.color = bad ? 'var(--bad)' : 'var(--ok)'; };
    const get = (url) => fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    const words = (text) => { const e = node('p', 'muted small', text); e.style.cssText = 'margin: 0; padding: 4px 16px 12px'; return e; };
    let asked = false;
    const load = async () => {
      if (asked) return;
      asked = true;
      const j = await get(base).then((r) => r.json()).catch(() => null);
      if (!j || !j.planets || !j.planets.length) return;
      j.planets.forEach((p) => sel.append(new Option(p.name + ' · ' + p.type, p.id)));
      box.hidden = false;
    };
    const when = () => { if (location.hash === '#templates') load(); };
    when();
    window.addEventListener('hashchange', when);
    document.querySelectorAll('[data-tab="templates"]').forEach((b) => b.addEventListener('click', load));
    sel.addEventListener('change', async () => {
      list.replaceChildren();
      say('');
      if (!sel.value) return;
      const picked = sel.value;
      list.append(words('Looking over the planet…'));
      const r = await get(base + '/' + picked).catch(() => null);
      const j = r ? await r.json().catch(() => ({})) : {};
      if (sel.value !== picked) return;
      list.replaceChildren();
      if (!r || !r.ok) { say(j.message || 'Could not read the scans, try again.', true); return; }
      if (!j.options.length) { list.append(words('None of its scanned raws make a P2 together.')); return; }
      j.options.forEach((o) => {
        const row = node('div', 'tpl'), top = node('div', 'row');
        top.append(node('b', '', o.name), node('span', 'chip muted', Math.round(o.price).toLocaleString() + ' ISK each'));
        const go = node('button', 'btn', 'Make the template');
        go.type = 'button';
        go.addEventListener('click', async () => {
          go.disabled = true;
          const m = await post(base + '/' + picked + '/' + o.p2).catch(() => null);
          const a = m ? await m.json().catch(() => ({})) : {};
          if (m && m.ok) { say(a.message); setTimeout(() => reloadOn('templates'), 700); } else { go.disabled = false; say(a.message || 'Could not make it, try again.', true); }
        });
        top.append(node('span', 'grow'), go);
        row.append(top, node('div', 'small', o.raws.map((n, i) => n + ': heat ' + Math.round(o.heat[i] * 100) + '%, ' + o.heads[i] + ' heads' + (o.others[i] ? ', ' + o.others[i] + ' corp extractor' + (o.others[i] === 1 ? '' : 's') + ' elsewhere on it' : '')).join(' · ')),
          node('div', 'muted small', o.km.toLocaleString() + ' km apart · scanned ' + new Date(o.scanned * 1000).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })));
        list.append(row);
      });
      if (!j.placed) list.append(words('This planet\'s scan isn\'t tied to EVE\'s map yet: the shape is right, its place isn\'t. Shift it onto the spots when you place it.'));
    });
  })();
  document.getElementById('tpl-file').addEventListener('change', async (e) => {
    const file = e.target.files && e.target.files[0];
    if (file) document.getElementById('tpl-body').value = await file.text();
  });
  document.getElementById('tpl-save').addEventListener('click', async () => {
    const r = await post(@json(route('devilsrage.pi.templates.store')), {
      body: document.getElementById('tpl-body').value,
      name: document.getElementById('tpl-name').value,
      note: document.getElementById('tpl-note').value,
      shared: document.getElementById('tpl-shared').checked,
    }).catch(() => null);
    const j = r ? await r.json().catch(() => ({})) : {};
    if (r && r.ok) { tplToast(j.message || 'Saved.'); setTimeout(() => reloadOn('templates'), 600); }
    else tplToast((j && j.message) || 'Could not save, try again.', true);
  });
  document.querySelectorAll('[data-copy-tpl]').forEach((b) => b.addEventListener('click', async () => {
    const was = b.textContent;
    try { await navigator.clipboard.writeText(tplData(b.dataset.copyTpl).body); b.textContent = 'Copied, import it in EVE'; }
    catch (e) { b.textContent = 'Copy failed'; }
    setTimeout(() => { b.textContent = was; }, 1800);
  }));
  document.querySelectorAll('[data-download-tpl]').forEach((b) => b.addEventListener('click', () => {
    const d = tplData(b.dataset.downloadTpl);
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([d.body], { type: 'application/json' }));
    a.download = (d.name.replace(/[^\w\- ]+/g, ' ').replace(/\s+/g, ' ').trim() || 'pi-template') + '.json';
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  }));
  // 18 Dec: ▶ Into EVE (desktop app): the template file into EVE's own Templates folder.
  document.querySelectorAll('[data-eve-tpl]').forEach((b) => b.addEventListener('click', () => {
    const d = tplData(b.dataset.eveTpl);
    const day = new Date().toISOString().slice(0, 10);
    try { window.open('https://dr-app.invalid/pi-template-to-eve?who=&planet=&what=' + encodeURIComponent(d.name || 'PI template') + '&day=' + day + '&body=' + encodeURIComponent(d.body), '_blank'); } catch (e) {}
  }));
  const eveClear = document.getElementById('eve-tpl-clear');
  if (eveClear) eveClear.addEventListener('click', () => { try { window.open('https://dr-app.invalid/pi-template-clear', '_blank'); } catch (e) {} });
  window.addEventListener('devils-rage-app:pi-template', (e) => { const el = document.getElementById('eve-tpl-said'); if (el) el.textContent = (e.detail && e.detail.said) || ''; });
  const tplSaid = (id, text) => { const b = document.querySelector('[data-copy-tpl="' + id + '"]'); if (b) { const was = b.textContent; b.textContent = text; setTimeout(() => { b.textContent = was; }, 2500); } };
  const patch = async (id, body) => { const r = await post(tplUrl(id), body).catch(() => null); if (r && r.ok) reloadOn('templates'); else tplSaid(id, 'Could not save, try again'); };
  document.querySelectorAll('[data-edit-tpl]').forEach((b) => b.addEventListener('click', () => {
    const ed = document.querySelector('[data-editor="' + b.dataset.editTpl + '"]');
    ed.hidden = !ed.hidden;
    if (!ed.hidden) ed.querySelector('input').focus();
  }));
  document.querySelectorAll('[data-save-tpl]').forEach((b) => b.addEventListener('click', () => {
    const ed = document.querySelector('[data-editor="' + b.dataset.saveTpl + '"]');
    const name = ed.querySelector('[data-field="name"]').value.trim();
    if (!name) { ed.querySelector('[data-field="name"]').focus(); return; }
    patch(b.dataset.saveTpl, { name, note: ed.querySelector('[data-field="note"]').value });
  }));
  document.querySelectorAll('[data-share-tpl]').forEach((c) => c.addEventListener('change', () => patch(c.dataset.shareTpl, { shared: c.checked })));
  document.querySelectorAll('[data-delete-tpl]').forEach((b) => b.addEventListener('click', async () => {
    if (!b.dataset.armed) {
      b.dataset.armed = '1'; b.textContent = 'Sure? Click again';
      setTimeout(() => { delete b.dataset.armed; b.textContent = 'Delete'; }, 4000);
      return;
    }
    const r = await post(tplUrl(b.dataset.deleteTpl, '/delete')).catch(() => null);
    if (r && r.ok) reloadOn('templates'); else b.textContent = 'Could not delete';
  }));
  const tplPlanet = document.getElementById('tpl-planet');
  if (tplPlanet) tplPlanet.addEventListener('change', () => {
    document.querySelectorAll('#tpl-corp .tpl[data-planet]').forEach((el) => { el.hidden = tplPlanet.value !== '' && el.dataset.planet !== tplPlanet.value; });
  });
  const test = document.getElementById('test');
  test.addEventListener('click', async () => {
    test.disabled = true;
    const r = await post(@json(route('devilsrage.pi.alerts.test'))).catch(() => null);
    const j = r && r.ok ? await r.json().catch(() => ({})) : {};
    toast(j.sent ? 'Sent. Check your Discord DMs.' : ('Could not send the DM. ' + (j.why || '')).trim(), !j.sent);
    test.disabled = false;
  });
})();
</script>
</body>
</html>
