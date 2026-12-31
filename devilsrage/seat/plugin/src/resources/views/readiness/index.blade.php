@extends('web::layouts.grids.12')

@section('title', 'Fleet planner')
@section('page_header', 'Fleet planner')

@section('full')
  @include('devilsrage::partials.flash')
  @include('devilsrage::readiness.style')

  <div class="d-flex flex-wrap align-items-center mb-3" style="gap: .5rem 1rem;">
    <span class="text-muted">Who can fly each fleet today: one pilot per account, picked so the whole fleet has the least left to train.</span>
    <a class="btn btn-sm {{ $onlyOmega ? 'btn-primary' : 'btn-outline-secondary' }} ml-auto" href="{{ route('devilsrage.readiness', $onlyOmega ? [] : ['omega' => 1]) }}">Only accounts with Omega now</a>
  </div>

  <div class="dr-fleets">
    @foreach($cards as $card)
      @php
        $match = $card['match'];
        $rest = $card['total'] - $match['ready'] - $match['soon'] - $match['unpicked'] - $match['empty'];
      @endphp
      <a class="dr-fleet" href="{{ route('devilsrage.fleets.show', array_filter(['fleet' => $card['fleet'], 'omega' => $onlyOmega ? 1 : null])) }}">
        <span class="d-flex align-items-baseline" style="gap: .5rem;">
          <b>{{ $card['fleet']->name }}</b>
          <span class="badge {{ $card['fleet']->user_id === null ? 'badge-danger' : 'badge-secondary' }}">{{ $card['fleet']->user_id === null ? 'corp' : 'yours' }}</span>
          <span class="ml-auto small text-muted">{{ $card['everyone'] ? 'everyone' : 'your accounts' }}</span>
        </span>
        <span class="dr-big">{{ $match['ready'] }}<small> of {{ $card['total'] }} ready</small></span>
        <span class="dr-bar" aria-hidden="true">
          @foreach(['ok' => $match['ready'], 'soon' => $match['soon'], 'later' => $rest] as $kind => $count)
            @if($count > 0)<i class="{{ $kind }}" style="flex: {{ $count }}"></i>@endif
          @endforeach
          @if($match['empty'] + $match['unpicked'] > 0)<i style="flex: {{ $match['empty'] + $match['unpicked'] }}"></i>@endif
        </span>
        <span class="small text-muted">
          @if($match['soon'] > 0){{ $match['soon'] }} within a week · @endif
          @if($rest > 0){{ $rest }} need longer · @endif
          @if($match['empty'] > 0)<span class="text-danger">{{ $match['empty'] }} without a pilot</span> · @endif
          @if($match['unpicked'] > 0)<span class="text-warning">{{ $match['unpicked'] }} ship{{ $match['unpicked'] === 1 ? '' : 's' }} still need a fit picked</span> · @endif
          {{ $card['total'] }} ship{{ $card['total'] === 1 ? '' : 's' }}
        </span>
        <span class="dr-lines">
          @foreach($match['lines'] as $line)
            <span title="{{ $line['fit_name'] ?? 'No fit picked yet' }}">
              @if($line['hull_id'])<img src="https://images.evetech.net/types/{{ $line['hull_id'] }}/icon?size=32" width="18" height="18" alt="">@endif
              {{ $line['count'] }}× {{ $line['hull'] }}
              @if($line['fit'] > 0)<em class="{{ $line['ready'] >= $line['count'] ? 'text-success' : 'text-warning' }}">{{ $line['ready'] }} can</em>@else<em class="text-warning">pick the fit</em>@endif
            </span>
          @endforeach
        </span>
      </a>
    @endforeach
    @if($cards === [])
      <p class="text-muted">No fleets yet. Start with one below.</p>
    @endif
  </div>

  <div class="card mt-3">
    <div class="card-header"><h3 class="card-title">New fleet</h3></div>
    <div class="card-body">
      <form method="post" action="{{ route('devilsrage.fleets.store') }}" class="form-inline" style="gap: .5rem 1rem;">
        @csrf
        <input name="name" class="form-control form-control-sm" maxlength="80" required placeholder="Name, e.g. Home defence" value="{{ old('name') }}" aria-label="Name">
        @if($canCorp)<label class="small mb-0"><input type="checkbox" name="corp" value="1" checked class="mr-1"> for the corp (everyone sees it, leaders change it)</label>@endif
        <button type="submit" class="btn btn-sm btn-primary">Make it</button>
      </form>
      @if($ideas !== [])
        <p class="small text-muted mt-3 mb-1">Or start from one of these. They bring the ships and numbers; you pick the exact fits.</p>
        <div class="d-flex flex-wrap" style="gap: .5rem;">
          @foreach($ideas as $name => $ships)
            <form method="post" action="{{ route('devilsrage.fleets.store') }}">
              @csrf
              <input type="hidden" name="name" value="{{ $name }}"><input type="hidden" name="idea" value="{{ $name }}">
              @if($canCorp)<input type="hidden" name="corp" value="1">@endif
              <button type="submit" class="btn btn-sm btn-outline-secondary text-left"><b>{{ $name }}</b><br><small>{{ implode(', ', array_map(fn ($ship) => $ship[1].' '.$ship[0], $ships)) }}</small></button>
            </form>
          @endforeach
        </div>
      @endif
    </div>
  </div>
@stop
