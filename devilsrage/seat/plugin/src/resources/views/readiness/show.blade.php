@extends('web::layouts.grids.12')

@section('title', $fleet->name)
@section('page_header', $fleet->name)

@php
  $isk = fn (float $value): string => abs($value) >= 1e9 ? number_format($value / 1e9, 2).'b' : number_format($value / 1e6, 0).'m';
  $sp = fn (int $points): string => $points >= 1e6 ? number_format($points / 1e6, 2).'M' : number_format($points / 1e3, 0).'k';
  $everyone = count($chosen) === count($members) && count($members) > 1;
  $formLines = $ships;
  for ($i = 0; $i < 3; $i++) { $formLines[] = ['fit' => 0, 'hull' => null, 'count' => null]; }
  $people = array_values(array_unique(array_merge([], ...array_map(fn ($line) => array_keys($line['people']), $match['lines']))));
  $people = array_values(array_filter($people, fn ($name) => collect($match['lines'])->contains(fn ($line) => array_sum($line['people'][$name] ?? []) > 0)));
@endphp

@section('full')
  @include('devilsrage::partials.flash')
  @include('devilsrage::readiness.style')

  <p class="mb-2"><a href="{{ route('devilsrage.readiness') }}"><i class="fas fa-arrow-left"></i> All fleets</a>
    <span class="badge {{ $fleet->user_id === null ? 'badge-danger' : 'badge-secondary' }} ml-2">{{ $fleet->user_id === null ? 'corp' : 'yours' }}</span>
    @if($fleet->notes)<span class="text-muted ml-2">{{ $fleet->notes }}</span>@endif</p>

  @if($trying)
    <div class="alert alert-warning py-2">You're trying a change. It isn't saved{{ $mayEdit ? ': press Save to keep it' : '' }}.</div>
  @endif

  <div class="card">
    <div class="card-header">
      <h3 class="card-title">{{ $match['ready'] }} of {{ $totals['ships'] }} ready to fly</h3>
      <div class="card-tools small text-muted pt-1">
        @if($match['soon'] > 0){{ $match['soon'] }} more within a week · @endif
        @if($totals['injectors'] > 0){{ number_format($totals['injectors']) }} Large Skill Injectors for the rest{{ $injectorPrice > 0 ? ' (≈ '.$isk($totals['injectors'] * $injectorPrice).' ISK)' : '' }} · @endif
        {{ $totals['no_ship'] }} without the ship · {{ $totals['no_implants'] }} without implants
        @if($match['empty'] > 0) · <span class="text-danger">{{ $match['empty'] }} seat{{ $match['empty'] === 1 ? '' : 's' }} with no account left</span>@endif
        @if($match['unpicked'] > 0) · <span class="text-warning">{{ $match['unpicked'] }} waiting for a fit</span>@endif
      </div>
    </div>
    @if($match['lines'] !== [])
      <div class="card-body p-0" style="overflow-x: auto;">
        <table class="table table-sm mb-0 dr-num">
          <thead><tr><th>Who could fly it</th><th class="text-right">Wanted</th><th class="text-right">Ready</th><th class="text-right">Within a week</th>
            @foreach($people as $name)<th class="text-right">{{ $name }}</th>@endforeach<th></th></tr></thead>
          <tbody>
            @foreach($match['lines'] as $line)
              <tr>
                <td style="white-space: nowrap;">@if($line['hull_id'])<img src="https://images.evetech.net/types/{{ $line['hull_id'] }}/icon?size=32" width="20" height="20" class="mr-1" alt="">@endif{{ $line['hull'] }}
                  <span class="small {{ $line['fit'] > 0 ? 'text-muted' : 'text-warning' }}">{{ $line['fit_name'] ?? 'pick the fit below' }}</span></td>
                <td class="text-right">{{ $line['count'] }}</td>
                @if($line['fit'] > 0)
                  <td class="text-right {{ $line['ready'] >= $line['count'] ? 'text-success' : 'text-danger' }}"><b>{{ $line['ready'] }}</b></td>
                  <td class="text-right">{{ $line['soon'] ?: '' }}</td>
                  @foreach($people as $name)
                    @php($one = $line['people'][$name] ?? ['ready' => 0, 'soon' => 0, 'later' => 0])
                    <td class="text-right" title="{{ $one['ready'] }} ready, {{ $one['soon'] }} within a week, {{ $one['later'] }} later">{{ $one['ready'] ?: '·' }}@if($one['soon'] > 0)<span class="text-warning small"> +{{ $one['soon'] }}</span>@endif</td>
                  @endforeach
                  <td class="text-right">
                    @if($canPlan)
                      <form method="post" action="{{ route('devilsrage.fleets.skillplan') }}" class="m-0">@csrf<input type="hidden" name="fit" value="{{ $line['fit'] }}">
                        <button type="submit" class="btn btn-xs btn-outline-secondary" title="Makes (or updates) a corp skill plan with exactly the skills this fit asks for">Make its skill plan</button></form>
                    @endif
                  </td>
                @else
                  <td colspan="{{ count($people) + 3 }}" class="text-muted small">Nothing to say until its fit is picked.</td>
                @endif
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      <div class="card-footer small text-muted">These count accounts, not characters. One account can count for several ships here; below it gets one seat.
        @if($common !== [])<br><b>Holding most pilots back:</b> {{ collect($common)->map(fn ($row, $skillId) => ($skillNames[$skillId] ?? $skillId).' '.$row['level'].' ('.$row['pilots'].')')->implode(', ') }}@endif</div>
    @endif
  </div>

  <div class="card">
    <div class="card-header"><h3 class="card-title">Who sits where</h3></div>
    <div class="card-body p-0" style="overflow-x: auto;">
      <table class="table table-sm mb-0 dr-num">
        <thead><tr><th>Ship</th><th>Pilot</th><th>Account</th><th>Skills</th><th class="text-right">Injectors</th><th>Has the ship</th><th>Implants in now</th><th>Still to train</th></tr></thead>
        <tbody>
          @php($emptySeats = collect($rows)->where('character_id', null)->countBy('fit_id'))
          @php($emptyShown = [])
          @forelse($rows as $index => $row)
            @if($row['character_id'] === null)
              @continue(isset($emptyShown[$row['fit_id']]))
              @php($emptyShown[$row['fit_id']] = true)
            @endif
            <tr>
              <td style="white-space: nowrap;"><img src="https://images.evetech.net/types/{{ $row['hull_id'] }}/icon?size=32" width="20" height="20" class="mr-1" alt="">{{ $row['hull'] }} <span class="text-muted small">{{ $row['fit'] }}</span></td>
              @if($row['character_id'] === null)
                <td colspan="7" class="text-danger">{{ $emptySeats[$row['fit_id']] }} without a pilot: no account left that SeAT knows the skills of.</td>
              @else
                <td style="white-space: nowrap;"><img src="https://images.evetech.net/characters/{{ $row['character_id'] }}/portrait?size=32" width="20" height="20" class="rounded mr-1" alt="">{{ $row['name'] }}</td>
                <td class="small" style="white-space: nowrap;">{{ $row['account']['name'] }}@if($row['account']['owner'] !== '' && count($chosen) > 1) · {{ $row['account']['owner'] }}@endif
                  @if($row['account']['omega'] === false)<span class="badge badge-warning" title="No Omega date on Your accounts, or it ran out">needs Omega</span>@endif</td>
                @if($row['skills'] === [])
                  <td class="text-success" style="white-space: nowrap;"><i class="fas fa-check"></i> ready</td><td></td>
                @else
                  <td style="white-space: nowrap;">{{ $sp($row['missing_points']) }} SP · ≈ {{ \DevilsRage\Seat\Skills\SkillMath::duration($row['seconds']) }}</td>
                  <td class="text-right" title="{{ $injectorPrice > 0 ? '≈ '.$isk($row['injectors'] * $injectorPrice).' ISK' : '' }}">{{ $row['injectors'] }}</td>
                @endif
                <td class="small" style="white-space: nowrap;">
                  @if(! $row['ship_known'])<span class="text-muted" title="Other people's hangars are for directors">not shown</span>
                  @elseif($row['ship'] === null)<span class="text-danger">no {{ $row['hull'] }}</span>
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
            <tr><td colspan="8" class="text-muted p-3">Pick the ships and their fits below.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <div class="card-footer small text-muted">
      Skills are what the fit's ship and modules need at the least, by trained levels (an Alpha clone flies with less). "Has the ship" looks at the pilot's own hangars, not the corp's.
      Implants: how many are in the clone they're in now; it doesn't say which are missing.
      @if($unknown > 0){{ $unknown }} character{{ $unknown === 1 ? '' : 's' }} left out: SeAT doesn't have their skills.@endif
    </div>
  </div>

  <form method="get" action="{{ route('devilsrage.fleets.show', $fleet) }}" id="dr-fleet-form">
    <div class="card">
      <div class="card-header"><h3 class="card-title">The fleet</h3>
        <div class="card-tools small text-muted pt-1">Pick the exact corp fit for each ship. Nothing is filled in for you.</div></div>
      <div class="card-body">
        <div class="d-flex flex-wrap" style="gap: .5rem 1.25rem;">
          @foreach($formLines as $index => $line)
            <div class="form-inline" style="gap: .35rem;">
              <input type="number" name="count[{{ $index }}]" value="{{ $line['count'] }}" min="0" max="60" class="form-control form-control-sm" style="width: 4.5rem;" aria-label="How many">
              <input type="hidden" name="hull[{{ $index }}]" value="{{ $line['hull'] }}">
              <select name="fit[{{ $index }}]" class="form-control form-control-sm" style="max-width: 20rem;" aria-label="Fit">
                <option value="">{{ $line['hull'] === null ? 'Add a ship…' : $line['hull'].': pick the fit…' }}</option>
                @foreach($line['hull'] === null ? $fits : $fits->sortBy(fn ($fit): int => ($fit->ship->typeName ?? '') === $line['hull'] ? 0 : 1) as $fit)
                  <option value="{{ $fit->fitting_id }}" @selected((int) $fit->fitting_id === (int) $line['fit'])>{{ $fit->ship->typeName ?? '?' }} · {{ $fit->name }}</option>
                @endforeach
              </select>
            </div>
          @endforeach
        </div>
        <p class="small text-muted mt-2 mb-0">Set a number to 0 to take a ship out.</p>
        @if($leader)
          <details class="mt-3 small" @if(! $everyone && count($chosen) > 1) open @endif>
            <summary>Whose accounts: {{ $everyone ? 'everyone' : implode(', ', array_intersect_key($members, array_flip($chosen))) }}</summary>
            <div class="dr-who mt-2">
              @foreach($members as $id => $name)
                <label><input type="checkbox" name="who[]" value="{{ $id }}" @checked(in_array((int) $id, $chosen, true))> {{ $name }}</label>
              @endforeach
            </div>
            <button type="button" class="btn btn-xs btn-outline-secondary mt-1" onclick="document.querySelectorAll('#dr-fleet-form [name=&quot;who[]&quot;]').forEach((box) => (box.checked = false))">Clear</button>
          </details>
        @endif
        <div class="d-flex flex-wrap align-items-center mt-3" style="gap: .5rem 1.25rem;">
          <label class="small mb-0"><input type="checkbox" name="omega" value="1" @checked($onlyOmega)> Only accounts with Omega now</label>
          <button type="submit" class="btn btn-sm btn-primary">Show</button>
        </div>
      </div>
    </div>
  </form>

  @if($mayEdit)
    <div class="card">
      <div class="card-body d-flex flex-wrap align-items-center" style="gap: .5rem 1rem;">
        <form method="post" action="{{ route('devilsrage.fleets.update', $fleet) }}" id="dr-fleet-save" class="form-inline" style="gap: .5rem;">
          @csrf
          <input name="name" value="{{ $fleet->name }}" maxlength="80" required class="form-control form-control-sm" aria-label="Name">
          <input name="notes" value="{{ $fleet->notes }}" maxlength="1000" class="form-control form-control-sm" style="width: 22rem; max-width: 100%;" placeholder="Notes: what it's for, who leads, what beats it" aria-label="Notes">
          <div id="dr-fleet-copy"></div>
          <button type="submit" class="btn btn-sm btn-primary">Save</button>
        </form>
        <form method="post" action="{{ route('devilsrage.fleets.delete', $fleet) }}" class="ml-auto" onsubmit="return this.dataset.sure === '1' || (this.dataset.sure = '1', this.querySelector('button').textContent = 'Sure? Remove it', false)">
          @csrf<button type="submit" class="btn btn-sm btn-outline-danger">Remove this fleet</button></form>
      </div>
    </div>
  @endif

  <script>
    document.getElementById('dr-fleet-save')?.addEventListener('submit', () => {
      const box = document.getElementById('dr-fleet-copy');
      box.innerHTML = '';
      document.querySelectorAll('#dr-fleet-form [name^="fit["], #dr-fleet-form [name^="count["], #dr-fleet-form [name^="hull["]').forEach((el) => {
        const copy = document.createElement('input');
        copy.type = 'hidden'; copy.name = el.name; copy.value = el.value;
        box.append(copy);
      });
    });
    function drCopy(id, button) {
      const text = document.getElementById(id).value;
      const done = () => { const label = button.textContent; button.textContent = '✓ Copied'; setTimeout(() => (button.textContent = label), 1500); };
      if (navigator.clipboard) navigator.clipboard.writeText(text).then(done, () => window.prompt('Copy:', text)); else window.prompt('Copy:', text);
    }
  </script>
@stop
