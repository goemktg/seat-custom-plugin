@extends('web::layouts.grids.12')

@php($title = $fit ? 'Edit fit · ' . $fit->fit_name : 'Add my own fit')
@php($bayLabels = ['fuel_bay' => 'Fuel bay', 'fleet_hangar' => 'Fleet hangar', 'fighter_bay' => 'Fighter bay', 'ship_maintenance_bay' => 'Ship maintenance bay'])

@section('title', $title)
@section('page_header', $title)
@section('page_description', 'My Stock')

@section('full')
  <form method="post" id="cp-fit-form" data-cp-busy="Saving…"
        action="{{ $fit ? route('custom-plugin.my-stock.update', $fit->id) : route('custom-plugin.my-stock.store') }}">
    @csrf
    @if($fit)@method('PUT')@endif

    <div class="row">
      <div class="col-lg-7">
        <div class="card">
          <div class="card-body">
            <div class="form-group">
              <label for="cp-fit-name">Fit name</label>
              <input type="text" id="cp-fit-name" name="fit_name" maxlength="100" aria-describedby="cp-fit-name-help"
                     class="form-control @error('fit_name') is-invalid @enderror" value="{{ old('fit_name', $fit?->fit_name) }}">
              <small id="cp-fit-name-help" class="form-text text-muted">
                A ship is counted for this fit only when its in-game name is exactly this, case included.
                Leave empty to use the name from the EFT's first line.
              </small>
              @error('fit_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="form-group mb-0">
              <label for="cp-eft">EFT</label>
              <textarea id="cp-eft" name="eft" rows="18" required spellcheck="false"
                        class="form-control text-monospace @error('eft') is-invalid @enderror" style="font-size: .8125rem"
                        placeholder="[Zirnitra, Zirni II]&#10;Damage Control II&#10;...">{{ old('eft', $fit?->eft) }}</textarea>
              @error('eft')<div class="invalid-feedback">{{ $message }}</div>@enderror
              <small class="form-text text-muted">
                Copy from the in-game fitting window (Copy to clipboard) and paste here. Modules are checked per slot;
                everything after the rigs (subsystems, drones, fighters, cargo) is checked as a minimum quantity
                anywhere in the cargo hold, drone bay, fighter bay or launch tubes, subsystem bay or fitted subsystems.
                A loaded launch tube counts as one fighter: asset data has no squadron size.
              </small>
            </div>
          </div>
        </div>
      </div>

      <div class="col-lg-5">
        <div class="card">
          <div class="card-header"><h3 class="card-title">Holds</h3></div>
          <div class="card-body">
            <p class="text-muted small">One item per line, as <code class="text-body">Name 100</code> or <code class="text-body">Name x100</code>. Ships need at least this much.</p>
            @foreach($bayFields as $field => $bay)
              <div class="form-group">
                <label for="cp-{{ $field }}">{{ $bayLabels[$field] }}</label>
                <textarea id="cp-{{ $field }}" name="{{ $field }}" rows="{{ $field === 'fuel_bay' || $field === 'fleet_hangar' ? 3 : 2 }}" spellcheck="false"
                          class="form-control form-control-sm @error($field) is-invalid @enderror">{{ old($field, \Goemktg\Seat\SeatCustomPlugin\Services\FitInput::toLines($fit?->bays[$bay] ?? null)) }}</textarea>
                @error($field)<div class="invalid-feedback">{{ $message }}</div>@enderror
              </div>
            @endforeach
            <div class="form-group mb-0">
              <label for="cp-container">Container contents</label>
              <textarea id="cp-container" name="container" rows="4" spellcheck="false" aria-describedby="cp-container-help"
                        class="form-control form-control-sm @error('container') is-invalid @enderror">{{ old('container', \Goemktg\Seat\SeatCustomPlugin\Services\FitInput::toLines($fit?->container)) }}</textarea>
              <small id="cp-container-help" class="form-text text-muted">Items inside containers in the cargo hold or fleet hangar.</small>
              @error('container')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
          </div>
        </div>

        <div class="card">
          <div class="card-header"><h3 class="card-title">Wanted ships</h3></div>
          <div class="card-body">
            <div class="form-group row mb-0">
              <label for="cp-target" class="col-8 col-form-label col-form-label-sm">How many do you want?</label>
              <div class="col-4">
                <input type="number" min="0" max="10000" id="cp-target" name="target"
                       class="form-control form-control-sm text-right @error('target') is-invalid @enderror" value="{{ old('target', $fit?->target ?? 0) }}">
              </div>
              @error('target')<div class="col-12 text-danger small">{{ $message }}</div>@enderror
            </div>
          </div>
        </div>
      </div>
    </div>
  </form>

  <div class="d-flex flex-wrap align-items-center mb-4">
    <button type="submit" form="cp-fit-form" class="btn btn-primary mr-2" id="cp-save"><span>Save fit</span></button>
    <a href="{{ route('custom-plugin.my-stock.index') }}" class="btn btn-default">Cancel</a>
  </div>
@stop

@push('javascript')
  <script>
    (function () {
      var form = document.getElementById('cp-fit-form');
      form.addEventListener('submit', function () {
        var button = document.getElementById('cp-save');
        button.querySelector('span').textContent = 'Saving…';
        setTimeout(function () { button.disabled = true; }, 0);
      });
    })();
  </script>
@endpush
@include('custom-plugin::partials.menu-active')
