@extends('web::layouts.grids.12')

@section('title', 'Fleet readiness')
@section('page_header', 'Fleet readiness')

@php
  $isk = fn (float $value): string => abs($value) >= 1e9 ? number_format($value / 1e9, 2).'b' : number_format($value / 1e6, 0).'m';
  $sp = fn (int $points): string => $points >= 1e6 ? number_format($points / 1e6, 2).'M' : number_format($points / 1e3, 0).'k';
  $formLines = [];
  foreach ($lines as $fitId => $count) { $formLines[] = [$fitId, $count, null]; }
  foreach ($start as $hull => $count) { $formLines[] = [0, $count, $hull]; }
  while (count($formLines) < max(6, count($lines) + 1)) { $formLines[] = [0, null, null]; }
@endphp

@section('full')
  @include('devilsrage::partials.flash')

  <form method="get" action="{{ route('devilsrage.readiness') }}" id="dr-ready-form">
    <div class="card">
      <div class="card-header">
        <h3 class="card-title">The fleet</h3>
        <div class="card-tools small text-muted pt-1">Corp fits. One character per account, picked so the whole fleet has the least left to train.</div>
      </div>
      <div class="card-body">
        @if($start !== [])
          <p class="small text-muted mb-2">Pick the exact corp fit for each ship, press Show, then Save as my fleet. Nothing is filled in for you.</p>
        @endif
        <div class="d-flex flex-wrap" style="gap: .5rem 1.25rem;">
          @foreach($formLines as $index => [$fitId, $count, $hull])
            <div class="form-inline" style="gap: .35rem;">
              <input type="number" name="count[{{ $index }}]" value="{{ $count }}" min="0" max="40" class="form-control form-control-sm" style="width: 4.5rem;" aria-label="How many">
              <select name="fit[{{ $index }}]" class="form-control form-control-sm" style="max-width: 17rem;" aria-label="Fit">
                <option value="">{{ $hull === null ? 'Add a ship…' : $hull.': pick the fit…' }}</option>
                @foreach($hull === null ? $fits : $fits->sortBy(fn ($fit): int => ($fit->ship->typeName ?? '') === $hull ? 0 : 1) as $fit)
                  <option value="{{ $fit->fitting_id }}" @selected((int) $fit->fitting_id === (int) $fitId)>{{ $fit->ship->typeName ?? '?' }} · {{ $fit->name }}</option>
                @endforeach
              </select>
            </div>
          @endforeach
        </div>
        <div class="d-flex flex-wrap align-items-center mt-3" style="gap: .5rem 1.25rem;">
          @if($admin)
            <div class="d-flex flex-wrap align-items-center small" style="gap: .25rem .75rem;">
              <span class="text-muted">Whose accounts:</span>
              @foreach($members as $id => $name)
                <label class="mb-0"><input type="checkbox" name="who[]" value="{{ $id }}" @checked(in_array((int) $id, $chosen, true))> {{ $name }}</label>
              @endforeach
              <span class="text-muted">(none ticked: yours)</span>
            </div>
          @endif
          <label class="small mb-0"><input type="checkbox" name="omega" value="1" @checked($onlyOmega)> Only accounts with Omega now</label>
          <button type="submit" class="btn btn-sm btn-primary">Show</button>
          <button type="submit" class="btn btn-sm btn-outline-primary" form="dr-ready-save" onclick="drReadySave()">Save as my fleet</button>
        </div>
      </div>
    </div>
  </form>
  <form method="post" action="{{ route('devilsrage.readiness.store') }}" id="dr-ready-save">@csrf<div id="dr-ready-copy"></div></form>

  <div class="card">
    <div class="card-header">
      <h3 class="card-title">{{ $totals['ready'] }} of {{ $totals['ships'] }} ready to fly</h3>
      <div class="card-tools small text-muted pt-1">
        @if($totals['injectors'] > 0){{ number_format($totals['injectors']) }} Large Skill Injectors for the rest{{ $injectorPrice > 0 ? ' (≈ '.$isk($totals['injectors'] * $injectorPrice).' ISK)' : '' }} · @endif
        {{ $totals['no_ship'] }} without the ship · {{ $totals['no_implants'] }} without implants
        @if($totals['empty'] > 0) · <span class="text-danger">{{ $totals['empty'] }} seat{{ $totals['empty'] === 1 ? '' : 's' }} with no account left</span>@endif
      </div>
    </div>
    <div class="card-body p-0" style="overflow-x: auto;">
      <table class="table table-sm mb-0" style="font-variant-numeric: tabular-nums;">
        <thead><tr><th>Ship</th><th>Pilot</th><th>Account</th><th>Skills</th><th class="text-right">Injectors</th><th>Has the ship</th><th>Implants in now</th><th>Still to train</th></tr></thead>
        <tbody>
          @forelse($rows as $index => $row)
            <tr>
              <td style="white-space: nowrap;"><img src="https://images.evetech.net/types/{{ $row['hull_id'] }}/icon?size=32" width="20" height="20" class="mr-1" alt="">{{ $row['hull'] }} <span class="text-muted small">{{ $row['fit'] }}</span></td>
              @if($row['character_id'] === null)
                <td colspan="7" class="text-danger">No account left that SeAT knows the skills of.</td>
              @else
                <td style="white-space: nowrap;"><img src="https://images.evetech.net/characters/{{ $row['character_id'] }}/portrait?size=32" width="20" height="20" class="rounded mr-1" alt="">{{ $row['name'] }}</td>
                <td class="small" style="white-space: nowrap;">{{ $row['account']['name'] }}@if($row['account']['owner'] !== '' && count($chosen) > 1) · {{ $row['account']['owner'] }}@endif
                  @if($row['account']['omega'] === false)<span class="badge badge-warning">needs Omega</span>@endif</td>
                @if($row['skills'] === [])
                  <td class="text-success" style="white-space: nowrap;"><i class="fas fa-check"></i> ready</td><td></td>
                @else
                  <td style="white-space: nowrap;">{{ $sp($row['missing_points']) }} SP · ≈ {{ \DevilsRage\Seat\Skills\SkillMath::duration($row['seconds']) }}</td>
                  <td class="text-right" title="{{ $injectorPrice > 0 ? '≈ '.$isk($row['injectors'] * $injectorPrice).' ISK' : '' }}">{{ $row['injectors'] }}</td>
                @endif
                <td class="small" style="white-space: nowrap;">
                  @if($row['ship'] === null)<span class="text-danger">no {{ $row['hull'] }}</span>
                  @elseif($row['ship']['percent'] >= 100)<span class="text-success">fitted</span>
                  @elseif($row['ship']['percent'] > 0){{ $row['ship']['percent'] }}% of the fit
                  @else another fit, or empty @endif
                  @if(($row['ship']['name'] ?? '') !== '')<span class="text-muted">{{ $row['ship']['name'] }}</span>@endif
                </td>
                <td class="small">{{ $row['implants'] > 0 ? $row['implants'] : '' }}@if($row['implants'] === 0)<span class="text-danger">none</span>@endif</td>
                <td class="small">
                  @if($row['skills'] !== [])
                    <details>
                      <summary>{{ collect($row['skills'])->map(fn ($level, $skillId) => ($skillNames[$skillId] ?? $skillId).' '.$level)->take(3)->implode(', ') }}{{ count($row['skills']) > 3 ? ' and '.(count($row['skills']) - 3).' more' : '' }}</summary>
                      {{ collect($row['skills'])->map(fn ($level, $skillId) => ($skillNames[$skillId] ?? $skillId).' '.$level)->implode(', ') }}
                    </details>
                    <textarea id="dr-ready-{{ $index }}" class="d-none">{{ $row['text'] }}</textarea>
                    <button type="button" class="btn btn-xs btn-outline-secondary" onclick="drCopy('dr-ready-{{ $index }}', this)" title="Paste into EVE's skill planner">⧉ Copy for EVE</button>
                  @endif
                </td>
              @endif
            </tr>
          @empty
            <tr><td colspan="8" class="text-muted p-3">Pick the ships above, then Show.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <div class="card-footer small text-muted">
      Skills are what the fit's ship and modules need, trained levels (an Alpha clone flies with less). "Has the ship" looks at the pilot's own hangars, not the corp's.
      Implants: how many are in the clone they're in now; it doesn't say which are missing.
      @if($unknown > 0){{ $unknown }} character{{ $unknown === 1 ? '' : 's' }} left out: SeAT doesn't have their skills.@endif
    </div>
  </div>

  <script>
    function drReadySave() {
      const box = document.getElementById('dr-ready-copy');
      box.innerHTML = '';
      document.querySelectorAll('#dr-ready-form [name^="fit["], #dr-ready-form [name^="count["]').forEach((el) => {
        const copy = document.createElement('input');
        copy.type = 'hidden'; copy.name = el.name; copy.value = el.value;
        box.append(copy);
      });
    }
    function drCopy(id, button) {
      const text = document.getElementById(id).value;
      const done = () => { const label = button.textContent; button.textContent = '✓ Copied'; setTimeout(() => (button.textContent = label), 1500); };
      if (navigator.clipboard) navigator.clipboard.writeText(text).then(done, () => window.prompt('Copy:', text)); else window.prompt('Copy:', text);
    }
  </script>
@stop
