@extends('web::layouts.grids.12')

@section('title', 'Fuel')
@section('page_header', 'Fuel')
@section('page_description', $corporation->name)

@php
  $n = static fn (int|float $v): string => number_format((int) round($v));
  $badge = ['green' => 'success', 'yellow' => 'warning', 'red' => 'danger'];
  $name = [];
@endphp

@section('full')
  @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
  @if(session('error'))<div class="alert alert-warning">{{ session('error') }}</div>@endif

  <div class="d-flex flex-wrap align-items-center mb-3">
    @if($corporations->count() > 1)
      <div class="dropdown mr-3 mb-2">
        <button class="btn btn-sm btn-outline-secondary dropdown-toggle" data-toggle="dropdown" type="button">{{ $corporation->name }}</button>
        <div class="dropdown-menu">
          @foreach($corporations as $c)
            <a class="dropdown-item" href="{{ route('custom-plugin.fuel.show', $c->corporation_id) }}">{{ $c->name }}</a>
          @endforeach
        </div>
      </div>
    @endif
    @if($structuresAt !== null)
      <span class="small mb-2 mr-3">Structures last changed {{ $structuresAt }} (UTC)</span>
    @endif
    @if($structuresOld && ! $noStructures)
      <span class="badge badge-warning mb-2 mr-3">The structure data is old; times below may be off.</span>
    @endif
    @if(! $canAssets)
      <span class="badge badge-secondary mb-2">Fuel in hangars and fuel bays need SeAT's corporation asset permission.</span>
    @elseif($assetsOld)
      <span class="badge badge-warning mb-2">The asset data is old; burn rates and stock may be off.</span>
    @endif
  </div>

  @if($noStructures)
    <div class="card"><div class="card-body">
      <p class="mb-1"><strong>SeAT has no structures for this corporation.</strong></p>
      <p class="text-muted mb-0">The corporation's structures must be synced in SeAT (a director's token with the structures scope).</p>
    </div></div>
  @endif

  @foreach($rows as $row)
    <div class="card @if($row['needsResupply']) card-outline card-danger @endif">
      <div class="card-header d-flex flex-wrap align-items-center">
        <h2 class="card-title mr-auto">{{ $row['system'] }}</h2>
        <span class="small text-muted">
          {{ $row['drills'] }} {{ $row['drills'] === 1 ? 'drill' : 'drills' }}, {{ $row['structures'] }} other {{ $row['structures'] === 1 ? 'structure' : 'structures' }}
          · stock {{ $row['source'] === 'corporation' ? 'in corporation hangars' : 'of your own characters' }}
        </span>
      </div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead><tr><th>Structure</th><th>Fuel runs out (UTC)</th><th class="text-right">Days left</th><th class="text-right">Add blocks</th><th class="text-right">Add gas</th><th></th></tr></thead>
          <tbody>
          @foreach($row['details'] as $d)
            <tr @if($d['needsResupply']) class="table-danger" @endif>
              <td>{{ $d['name'] }} @if($d['isDrill'])<span class="badge badge-info">Metenox</span>@endif
                @if(! $d['isDrill'] && $d['burnUnknown'])<span class="small text-muted">{{ $d['bayKnown'] ? 'burn rate unknown' : 'fuel bay not known' }}</span>@endif</td>
              <td>{{ $d['expires'] ?? 'unknown' }}</td>
              <td class="text-right">{{ number_format($d['remainingDays'], 1) }}</td>
              <td class="text-right">{{ $n($d['blocksToAdd']) }}</td>
              <td class="text-right">{{ $d['isDrill'] ? $n($d['gasToAdd']) : '–' }}</td>
              <td class="text-right">
                @if($d['mark'])
                  <span class="badge badge-secondary" title="since {{ $d['mark']['markedAt'] }} UTC">Waiting for SeAT to show it</span>
                  <form method="post" action="{{ route('custom-plugin.fuel.unmark', [$corporation->corporation_id, $d['structureId']]) }}" class="d-inline">@csrf @method('DELETE')
                    <button class="btn btn-xs btn-link" type="submit">Undo</button></form>
                @elseif($d['needsResupply'])
                  <form method="post" action="{{ route('custom-plugin.fuel.mark', [$corporation->corporation_id, $d['structureId']]) }}" class="d-inline">@csrf
                    <button class="btn btn-xs btn-outline-primary" type="submit">I added fuel</button></form>
                @endif
              </td>
            </tr>
          @endforeach
          </tbody>
        </table>
      </div>
      @if($row['blocks'] !== null)
        <div class="card-footer small">
          Stock here (current / target):
          @foreach([['Fuel blocks', $row['blocks']], ['Magmatic gas', $row['gas']]] as [$label, $item])
            <span class="mr-3">{{ $label }} <span class="badge badge-{{ $badge[$item['status']] }}">{{ $n($item['current']) }} / {{ $n($item['target']) }}</span></span>
          @endforeach
          <span class="text-muted d-block">Target: refilling every structure here to {{ $settings['drillDays'] }} days (drills) / {{ $settings['structureDays'] }} days (others), twice over. A target of 0 means no drills here and the fuel use of the other structures is not known yet.</span>
        </div>
      @elseif($row['source'] === 'corporation')
        <div class="card-footer small text-muted">Stock in the corporation hangars needs SeAT's corporation asset permission.</div>
      @endif
    </div>
  @endforeach

  @if($reserve !== null)
    <div class="card">
      <div class="card-header"><h2 class="card-title">Reserve · {{ $reserve['location'] }}</h2></div>
      <div class="card-body small">
        @foreach([['Fuel blocks', $reserve['blocks']], ['Magmatic gas', $reserve['gas']]] as [$label, $item])
          <span class="mr-3">{{ $label }} <span class="badge badge-{{ $badge[$item['status']] }}">{{ $n($item['current']) }} / {{ $n($item['target']) }}</span></span>
        @endforeach
        <span class="text-muted">Target: the fuel for all drills and structures at the chosen days, twice over.</span>
      </div>
    </div>
  @endif

  @if($canManage)
    <div class="card">
      <div class="card-header"><h2 class="card-title">Settings</h2></div>
      <form method="post" action="{{ route('custom-plugin.fuel.settings', $corporation->corporation_id) }}">
        @csrf
        <div class="card-body">
          <div class="form-row">
            @foreach([['drill_days', 'drillDays', 'Days of fuel to fill to · Metenox drills'], ['structure_days', 'structureDays', 'Days of fuel to fill to · other structures']] as [$field, $key, $label])
              <div class="form-group col-md-6">
                <label for="{{ $field }}">{{ $label }}</label>
                <div class="input-group">
                  <input id="{{ $field }}" name="{{ $field }}" type="number" step="1" min="{{ $minDays }}" max="{{ $maxDays }}" required
                    class="form-control @error($field) is-invalid @enderror" value="{{ old($field, $settings[$key]) }}">
                  <div class="input-group-append"><span class="input-group-text">days</span></div>
                </div>
                <small class="text-muted">{{ $minDays }} to {{ $maxDays }}. 61 days is about 2 months.</small>
                @error($field)<div class="text-danger small">{{ $message }}</div>@enderror
              </div>
            @endforeach
          </div>
          <div class="form-group">
            <label for="reserve">Reserve place</label>
            <select id="reserve" name="reserve" class="form-control">
              <option value="">None</option>
              @foreach($reserveChoices as $id => $label)
                <option value="{{ $id }}" @selected($settings['reserveLocationId'] === $id)>{{ $label }}</option>
              @endforeach
            </select>
            <small class="text-muted">Fuel in this place's corporation hangars is the reserve.</small>
            @error('reserve')<div class="text-danger small">{{ $message }}</div>@enderror
          </div>
          <div class="form-group mb-0">
            <label for="systems">Systems counted from corporation hangars</label>
            <select id="systems" name="systems[]" class="form-control" multiple data-placeholder="Search systems">
              @foreach($systemChoices as $id => $label)
                <option value="{{ $id }}" @selected(in_array($id, array_map('intval', old('systems', $settings['systems'])), true))>{{ $label }}</option>
              @endforeach
            </select>
            <small class="text-muted">Systems where the corporation has structures. A ticked system counts the fuel in the corporation hangars there; the others count the fuel of your own linked characters.</small>
            @error('systems')<div class="text-danger small">{{ $message }}</div>@enderror
          </div>
        </div>
        <div class="card-footer"><button class="btn btn-primary btn-sm" type="submit">Save settings</button></div>
      </form>
    </div>
  @endif
@endsection

@push('javascript')
  <script>
    (function () {
      var select = $('#systems');
      if (select.length && $.fn.select2) {
        select.select2({ width: '100%', placeholder: select.data('placeholder'), closeOnSelect: false });
      }
    })();
  </script>
@endpush

@include('custom-plugin::partials.menu-active')
