@extends('web::layouts.grids.12')

@section('title', 'My Stock')
@section('page_header', 'My Stock')
@section('page_description', 'Ships and parts of your own characters')

@php
  use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\FitSet;
  $counted = collect($lines)->where('status', FitSet::ACTIVE);
  $wanted = $counted->sum('target');
  $ready = $counted->sum('ready');
  $toFix = $counted->sum('needFix');
  $missing = $counted->sum('missing');
  $anyPlace = $settings['systems'] !== [] || $settings['includeCurrent'];
  $hangarValue = $settings['corporationId'] !== null ? $settings['corporationId'] . ':' . $settings['locationId'] : '';
@endphp

@section('full')
  {{-- who is counted, and how fresh --}}
  <div class="d-flex flex-wrap align-items-center mb-3 cp-toolbar">
    <p class="mb-2 mr-3">
      <i class="fas fa-user-astronaut mr-1" aria-hidden="true"></i>
      <strong>{{ $characters['counted'] }}</strong> {{ $characters['counted'] === 1 ? 'character' : 'characters' }} linked to your SeAT account are counted
      @if($characters['names'] !== [])<span class="cp-tip" tabindex="0" title="{{ implode(', ', $characters['names']) }}">(who?)</span>@endif
      @if($characters['excluded'] > 0)
        <span class="text-muted">{{ $characters['excluded'] }} removed from the account {{ $characters['excluded'] === 1 ? 'is' : 'are' }} left out.</span>
      @endif
    </p>
    @if($characters['syncedAt'] !== null)
      <span class="small mb-2 mr-3" title="{{ $characters['syncedAt'] }}">Assets last changed {{ \Illuminate\Support\Carbon::parse($characters['syncedAt'])->diffForHumans() }}</span>
    @endif
    @if($characters['counted'] > 0 && $characters['withAssets'] < $characters['counted'])
      <span class="badge badge-warning mb-2 mr-3">{{ $characters['counted'] - $characters['withAssets'] }} of them {{ $characters['counted'] - $characters['withAssets'] === 1 ? 'has' : 'have' }} no synced assets in SeAT.</span>
    @endif
  </div>

  @if($characters['counted'] === 0)
    <div class="card"><div class="card-body">
      <p class="mb-1"><strong>No character is linked to your SeAT account.</strong></p>
      <p class="text-muted mb-0">Link a character in SeAT (Profile → Linked characters). Only characters on your own account are counted here, and only while they stay linked.</p>
    </div></div>
  @endif

  <div class="row cp-mystock">
    <div class="col-xl-8">

      {{-- my fits --}}
      <div class="card">
        <div class="card-header d-flex flex-wrap align-items-center">
          <h2 class="card-title mr-auto">My fits</h2>
          <a href="{{ route('custom-plugin.my-stock.create') }}" class="btn btn-sm btn-primary @if(count($lines) >= $limits['fits']) disabled @endif"><i class="fas fa-plus mr-1" aria-hidden="true"></i>Add my own fit</a>
        </div>
        @if($lines === [])
          <div class="card-body">
            <p class="mb-1"><strong>No fit on your list yet.</strong></p>
            <p class="text-muted mb-0">Add a fit of your own (paste it in EFT format), or pick one of a corporation you can view below. Then say how many of each you want.</p>
          </div>
        @else
          <div class="table-responsive">
            <table class="table table-sm cp-num mb-0">
              <thead>
                <tr>
                  <th scope="col">Fit</th>
                  <th scope="col" class="text-right">Wanted</th>
                  <th scope="col" class="text-right">Ready</th>
                  <th scope="col" class="text-right">To fix</th>
                  <th scope="col" class="text-right">Missing</th>
                  <th scope="col">Where</th>
                  <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
              </thead>
              <tbody>
                @foreach($lines as $line)
                  @php($inactive = $line['status'] !== FitSet::ACTIVE)
                  <tr @class(['text-muted' => $inactive])>
                    <td>
                      @if($line['status'] === FitSet::HIDDEN)
                        <em>Not shown</em>
                        <div class="small">You no longer have access to this corporation's fits. The line and your wanted number are kept and come back with the access.</div>
                      @elseif($line['status'] === FitSet::UNAVAILABLE)
                        <em>Corporation fit gone</em>
                        <div class="small">The corporation fit this line pointed at was deleted. Remove the line.</div>
                      @else
                        <strong>{{ $line['name'] }}</strong>
                        <div class="small text-muted">
                          {{ $line['hull'] ?? ('Type #' . $line['shipTypeId']) }}
                          @if($line['corpFitId'] !== null) · {{ $line['corporationName'] }} · {{ $line['doctrine'] }} @else · your own fit @endif
                        </div>
                        @if($line['gone'])<span class="badge badge-warning" title="This corporation fit is no longer on the doctrine site. It still counts until someone deletes it.">Gone from the doctrine site</span>@endif
                        @if($line['status'] === FitSet::CONFLICT)
                          <div class="small text-danger">Not counted: "{{ $line['conflictName'] }}" on the same hull has the same name and was added first. Remove one of them.</div>
                        @endif
                      @endif
                    </td>
                    <td class="text-right">
                      <label class="sr-only" for="cp-target-{{ $line['id'] }}">Wanted ships of {{ $line['name'] !== '' ? $line['name'] : 'this line' }}</label>
                      <input type="number" min="0" max="{{ $limits['target'] }}" id="cp-target-{{ $line['id'] }}" name="targets[{{ $line['id'] }}]" form="cp-targets-form"
                             class="form-control form-control-sm text-right cp-target" value="{{ old('targets.' . $line['id'], $line['target']) }}">
                    </td>
                    @if($inactive)
                      <td class="text-right">–</td><td class="text-right">–</td><td class="text-right">–</td><td>–</td>
                    @else
                      <td class="text-right">{{ $line['ready'] }}</td>
                      <td class="text-right">@if($line['needFix'] > 0)<span class="badge badge-warning">{{ $line['needFix'] }}</span>@else 0 @endif</td>
                      <td class="text-right">@if($line['missing'] > 0)<span class="badge badge-danger">{{ $line['missing'] }}</span>@else 0 @endif</td>
                      <td class="small">
                        @forelse($line['places'] as $place => $n) {{ $place }} ×{{ $n }}@if(! $loop->last), @endif @empty <span class="text-muted">none counted</span> @endforelse
                      </td>
                    @endif
                    <td class="text-nowrap text-right">
                      @if($line['corpFitId'] === null && ! $inactive)
                        <a href="{{ route('custom-plugin.my-stock.edit', $line['id']) }}" class="btn btn-sm btn-default" aria-label="Edit {{ $line['name'] }}">Edit</a>
                      @endif
                      <form method="post" class="d-inline" action="{{ route('custom-plugin.my-stock.destroy', $line['id']) }}"
                            data-confirm="Remove {{ $line['name'] !== '' ? $line['name'] : 'this line' }} from your list?{{ $line['corpFitId'] !== null ? ' The corporation fit itself stays.' : ' This fit of yours is deleted.' }}"
                            onsubmit="return confirm(this.dataset.confirm)">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-sm btn-link text-danger" aria-label="Remove {{ $line['name'] !== '' ? $line['name'] : 'this line' }}">Remove</button>
                      </form>
                    </td>
                  </tr>
                @endforeach
              </tbody>
              <tfoot>
                <tr class="font-weight-bold">
                  <td>Total</td>
                  <td class="text-right">{{ number_format($wanted) }}</td>
                  <td class="text-right">{{ number_format($ready) }}</td>
                  <td class="text-right">{{ number_format($toFix) }}</td>
                  <td class="text-right">{{ number_format($missing) }}</td>
                  <td colspan="2"></td>
                </tr>
              </tfoot>
            </table>
          </div>
          <div class="card-footer d-flex flex-wrap align-items-center">
            <form method="post" id="cp-targets-form" action="{{ route('custom-plugin.my-stock.targets') }}" data-cp-busy="Saving…">
              @csrf
              <button type="submit" class="btn btn-sm btn-primary"><span>Save wanted numbers</span></button>
            </form>
            @error('targets.*')<span class="text-danger small ml-2">{{ $message }}</span>@enderror
            <span class="small text-muted ml-auto">
              {{ $countedShips }} of your {{ $allShips }} {{ $allShips === 1 ? 'ship' : 'ships' }} in hangars {{ $countedShips === 1 ? 'is' : 'are' }} in counted places.
              @if($unknownPlaceItems > 0)<span class="cp-tip" title="SeAT has no system for these places, usually a structure your character cannot dock at.">{{ $unknownPlaceItems }} items in places not known.</span>@endif
            </span>
          </div>
        @endif
        @if(! $anyPlace)
          <div class="alert alert-warning mb-0 rounded-0">Choose at least one system under Settings, or turn on the system your characters are in. Until then nothing is counted.</div>
        @endif
        <div class="card-body border-top">
          <form method="post" action="{{ route('custom-plugin.my-stock.store-corporation') }}" class="form-inline" data-cp-busy="Adding…">
            @csrf
            <label for="cp-corp-fit" class="mr-2">Add a corporation fit</label>
            <select name="corp_fit_id" id="cp-corp-fit" class="form-control form-control-sm mr-2 mb-1 mw-100 @error('corp_fit_id') is-invalid @enderror" @disabled($corporationFits === [])>
              @forelse($corporationFits as $choice)
                <option value="{{ $choice['id'] }}">{{ $choice['label'] }}</option>
              @empty
                <option value="">No corporation fit to add</option>
              @endforelse
            </select>
            <button type="submit" class="btn btn-sm btn-default mb-1" @disabled($corporationFits === [])>Add</button>
            @error('corp_fit_id')<div class="text-danger small w-100 mt-1">{{ $message }}</div>@enderror
          </form>
          <p class="small text-muted mt-2 mb-0">A corporation fit follows the corporation's changes; only the wanted number is yours. You see the fits of corporations you may open in Hangar Check.</p>
        </div>
      </div>

      {{-- still to get --}}
      <div class="card">
        <div class="card-header d-flex flex-wrap align-items-center">
          <h2 class="card-title mr-auto">Still to get</h2>
          @if($toGet !== [])
            <button type="button" class="btn btn-sm btn-default" id="cp-copy" data-cp-copy="#cp-copy-text"><i class="far fa-copy mr-1" aria-hidden="true"></i><span>Copy all</span></button>
          @endif
        </div>
        @if($toGet === [])
          <div class="card-body text-muted">
            @if($counted->isEmpty() || $wanted === 0) Nothing is wanted yet. @else Nothing to get: the ships and parts you have cover what you want. @endif
          </div>
        @else
          <div class="card-body pb-2">
            <p class="small text-muted mb-2">
              {{ count($toGet) }} {{ count($toGet) === 1 ? 'item' : 'items' }} for the ships you are missing and the ships to fix, less the loose parts you hold in the counted places @if($corpHangar['allowed']) and in {{ $corpHangar['label'] }} @endif.
            </p>
            <textarea id="cp-copy-text" class="sr-only" readonly tabindex="-1" aria-hidden="true">{{ $copyText }}</textarea>
            <div class="table-responsive">
              <table class="table table-sm cp-num mb-0">
                <thead><tr><th scope="col">Item</th><th scope="col" class="text-right">Quantity</th></tr></thead>
                <tbody>
                  @foreach($toGet as $typeId => $qty)
                    <tr><td>{{ $names[$typeId] ?? ('Type #' . $typeId) }}</td><td class="text-right">{{ number_format($qty) }}</td></tr>
                  @endforeach
                </tbody>
              </table>
            </div>
          </div>
        @endif
        <div class="sr-only" role="status" aria-live="polite" id="cp-copy-status"></div>
      </div>

      {{-- ships to fix --}}
      @if($problemGroups !== [])
        <div class="card">
          <div class="card-header"><h2 class="card-title">Ships to fix <span class="badge badge-warning">{{ count($report->problems) }}</span></h2></div>
          @foreach($problemGroups as $group)
            @php($fit = $group['fit'])
            <h3 class="cp-group">{{ $fit->name }} <small class="text-muted">{{ $names[$fit->shipTypeId] ?? '' }} · {{ count($group['problems']) }} of {{ $group['named'] }} need fixing</small></h3>
            @foreach($group['problems'] as $problem)
              @php($match = $problem['match'])
              <div class="cp-ship">
                <div class="d-flex flex-wrap align-items-baseline mb-1">
                  @if($match->itemsToAdd() > 0)<span class="badge badge-danger mr-1">{{ $match->itemsToAdd() }} {{ $match->itemsToAdd() === 1 ? 'item' : 'items' }} to add</span>@endif
                  @if($match->itemsToRemove() > 0)<span class="badge badge-warning mr-1">{{ $match->itemsToRemove() }} {{ $match->itemsToRemove() === 1 ? 'item' : 'items' }} to remove</span>@endif
                </div>
                @include('custom-plugin::hangar._diff', ['match' => $match, 'names' => $names])
              </div>
            @endforeach
          @endforeach
        </div>
      @endif

      {{-- capital hulls --}}
      <div class="card">
        <div class="card-header d-flex align-items-center">
          <h2 class="card-title mr-auto">Capital hulls <span class="badge badge-secondary">{{ array_sum(array_map(static fn ($c) => $c['assembled'] + $c['packaged'], $capitals)) }}</span></h2>
          @if($capitals !== [])
            <button type="button" class="btn btn-sm btn-default" data-toggle="modal" data-target="#cp-cap-all"><i class="fas fa-list" aria-hidden="true"></i> View all</button>
          @endif
        </div>
        @if($capitals === [])
          <div class="card-body text-muted">None of your characters holds a capital hull.</div>
        @else
          <div class="list-group list-group-flush">
            @foreach($capitals as $i => $capital)
              <div class="list-group-item p-0">
                <button type="button" class="btn btn-block text-left d-flex align-items-center px-3 py-2 cp-cap-toggle" data-toggle="collapse" data-target="#cp-cap-{{ $i }}" aria-expanded="false" aria-controls="cp-cap-{{ $i }}">
                  <span class="mr-auto"><strong>{{ $capital['name'] }}</strong></span>
                  <span class="text-muted small mr-3">{{ $capital['assembled'] }} assembled · {{ $capital['packaged'] }} packaged</span>
                  <span class="badge badge-primary">{{ $capital['assembled'] + $capital['packaged'] }}</span>
                  <i class="fas fa-chevron-down ml-2 small" aria-hidden="true"></i>
                </button>
                <div class="collapse" id="cp-cap-{{ $i }}">
                  <ul class="list-unstyled small px-3 pb-2 mb-0">
                    @foreach($capital['places'] as $place)
                      <li class="d-flex"><span class="mr-auto">{{ $place['label'] }}</span><span class="text-muted">{{ $place['assembled'] }} assembled · {{ $place['packaged'] }} packaged</span></li>
                    @endforeach
                  </ul>
                </div>
              </div>
            @endforeach
          </div>
        @endif
        @if($capitals !== [])
          <div class="modal fade" id="cp-cap-all" tabindex="-1" role="dialog" aria-labelledby="cp-cap-all-title" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
              <div class="modal-content">
                <div class="modal-header">
                  <h3 class="modal-title h5" id="cp-cap-all-title">Capital hulls <span class="badge badge-secondary">{{ count($capitalList) }}</span></h3>
                  <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body">
                  <label for="cp-cap-filter" class="sr-only">Filter by hull, ship name, character or place</label>
                  <input type="search" id="cp-cap-filter" class="form-control form-control-sm mb-2" placeholder="Filter by hull, ship name, character or place">
                  <div class="table-responsive">
                    <table class="table table-sm mb-0" id="cp-cap-table">
                      <thead><tr><th scope="col">Hull</th><th scope="col">Ship name</th><th scope="col">Status</th><th scope="col">Character</th><th scope="col">Location</th></tr></thead>
                      <tbody>
                        @foreach($capitalList as $row)
                          <tr>
                            <td>{{ $row['hull'] }}@if($row['quantity'] > 1) ×{{ number_format($row['quantity']) }}@endif</td>
                            <td>{{ $row['name'] }}</td>
                            <td>{{ $row['assembled'] ? 'Assembled' : 'Packaged' }}</td>
                            <td>{{ $row['character'] }}</td>
                            <td>{{ $row['place'] }}</td>
                          </tr>
                        @endforeach
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>
          </div>
        @endif
        <div class="card-footer small text-muted">Every capital hull your characters hold, packaged or assembled, wherever it lies. Not limited to the systems you count in.</div>
      </div>
    </div>

    {{-- settings --}}
    <div class="col-xl-4">
      <div class="card">
        <div class="card-header"><h2 class="card-title">Where to count</h2></div>
        <div class="card-body">
          <p class="small text-muted">Ships and parts are counted in your personal hangars (and the containers there) in these systems.</p>
          @if($systems === [])
            <p class="text-muted mb-2">No system chosen.</p>
          @else
            <ul class="list-unstyled mb-2">
              @foreach($systems as $system)
                <li class="d-flex align-items-center">
                  <span class="mr-auto">{{ $system['name'] }}</span>
                  <form method="post" action="{{ route('custom-plugin.my-stock.systems.destroy', $system['id']) }}" data-cp-busy="…">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-link text-danger" aria-label="Stop counting {{ $system['name'] }}">Remove</button>
                  </form>
                </li>
              @endforeach
            </ul>
          @endif
          <form method="post" action="{{ route('custom-plugin.my-stock.systems.store') }}" class="form-inline" data-cp-busy="Adding…">
            @csrf
            <label for="cp-system" class="sr-only">Add a system</label>
            <input type="text" id="cp-system" name="system" list="cp-system-list" maxlength="100" autocomplete="off" placeholder="System name, e.g. Nisuwa" required
                   class="form-control form-control-sm mr-2 mb-1 @error('system') is-invalid @enderror" value="{{ old('system') }}">
            <datalist id="cp-system-list">
              @foreach(array_unique(array_merge($hangarSystems, $currentSystems)) as $name)<option value="{{ $name }}"></option>@endforeach
            </datalist>
            <button type="submit" class="btn btn-sm btn-default mb-1" @disabled(count($systems) >= $limits['systems'])>Add</button>
            @error('system')<div class="text-danger small w-100">{{ $message }}</div>@enderror
          </form>
          <p class="small text-muted mt-1 mb-0">The list suggests the systems where your characters have hangar items or are now.</p>
        </div>
      </div>

      <div class="card">
        <div class="card-header"><h2 class="card-title">Settings</h2></div>
        <form method="post" action="{{ route('custom-plugin.my-stock.settings') }}" data-cp-busy="Saving…">
          @csrf
          <div class="card-body">
            <div class="custom-control custom-checkbox mb-3">
              <input type="checkbox" class="custom-control-input" id="cp-include-current" name="include_current" value="1" @checked(old('include_current', $settings['includeCurrent']))>
              <label class="custom-control-label" for="cp-include-current">Also count the system each character is in now</label>
              <small class="form-text text-muted">A ship counts when its owner is in the same system.</small>
            </div>

            <div class="form-group">
              <label for="cp-hangar">Take parts from a corporation hangar</label>
              <select name="hangar" id="cp-hangar" class="form-control form-control-sm mw-100 @error('hangar') is-invalid @enderror">
                <option value="">None</option>
                @foreach($hangarChoices as $choice)
                  <option value="{{ $choice['value'] }}" @selected(old('hangar', $hangarValue) === $choice['value'])>{{ $choice['label'] }}</option>
                @endforeach
                @if($settings['corporationId'] !== null && ! collect($hangarChoices)->contains('value', $hangarValue))
                  <option value="{{ $hangarValue }}" selected>{{ $corpHangar['label'] }} (no access now)</option>
                @endif
              </select>
              @error('hangar')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
              <label for="cp-division" class="mt-2">Division</label>
              <select name="division" id="cp-division" class="form-control form-control-sm w-auto @error('division') is-invalid @enderror">
                <option value="">–</option>
                @for($d = 1; $d <= 7; $d++)<option value="{{ $d }}" @selected((int) old('division', $settings['division']) === $d)>{{ $d }}</option>@endfor
              </select>
              @error('division')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
              <small class="form-text text-muted">What sits there, containers included, is taken off what you still have to get. Needs SeAT's corporation asset permission. Optional.</small>
              @if($corpHangar['configured'] && ! $corpHangar['allowed'])
                <div class="small text-danger mt-1">You no longer have the asset permission for {{ $corpHangar['label'] }}; it is left out until you do.</div>
              @endif
            </div>
          </div>
          <div class="card-footer"><button type="submit" class="btn btn-sm btn-primary"><span>Save settings</span></button></div>
        </form>
      </div>
    </div>
  </div>
@stop

@push('head')
  <style>
    .cp-mystock .cp-ship { padding: .75rem 1.25rem; border-top: 1px solid rgba(0,0,0,.125); }
    .cp-mystock .cp-group { margin: 0; padding: 1rem 1.25rem 0; font-size: 1rem; font-weight: 600; border-top: 1px solid rgba(0,0,0,.125); }
    .cp-mystock .cp-group:first-of-type { border-top: 0; }
    .cp-mystock .cp-group small { font-size: .8125rem; font-weight: 400; margin-left: .25rem; }
    .cp-mystock .cp-group + .cp-ship { border-top: 0; }
    .cp-strip { display: grid; gap: .25rem; }
    .cp-strip-row { display: grid; grid-template-columns: 6.5rem 1fr; gap: .5rem; align-items: start; }
    .cp-strip-row dt { font-size: .75rem; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; opacity: .7; padding-top: .2rem; margin: 0; }
    .cp-strip-row dd { margin: 0; display: flex; flex-wrap: wrap; gap: .25rem; }
    .cp-chip { font-weight: 500; font-size: .8125rem; white-space: normal; text-align: left; }
    .cp-strip-quiet dt { font-style: italic; }
    .cp-strip-quiet .cp-chip { font-weight: 400; border: 1px solid rgba(128, 128, 128, .35); }
    .cp-num td, .cp-num th { font-variant-numeric: tabular-nums; vertical-align: middle; }
    .cp-target { width: 5.5rem; margin-left: auto; }
    .cp-tip { border-bottom: 1px dotted currentColor; cursor: help; }
    .cp-mystock details > summary { cursor: pointer; min-height: 1.5rem; }
    .cp-mystock .badge, .cp-mystock .small, .cp-mystock small { font-size: .8125rem; }
    .cp-cap-toggle[aria-expanded="true"] .fa-chevron-down { transform: rotate(180deg); }
    @media (prefers-reduced-motion: no-preference) { .cp-cap-toggle .fa-chevron-down { transition: transform .15s; } }
    @media (max-width: 575.98px) { .cp-strip-row { grid-template-columns: 1fr; gap: .125rem; } }
  </style>
@endpush

@push('javascript')
  <script>
    (function () {
      // a button that was pressed reacts at once, and cannot be pressed twice
      document.querySelectorAll('form[data-cp-busy]').forEach(function (form) {
        form.addEventListener('submit', function () {
          var button = form.querySelector('button[type="submit"]');
          if (!button) { return; }
          var label = button.querySelector('span');
          if (label && form.dataset.cpBusy && form.dataset.cpBusy !== '…') { label.textContent = form.dataset.cpBusy; }
          setTimeout(function () { button.disabled = true; }, 0);
        });
      });

      var copy = document.getElementById('cp-copy');
      if (copy) {
        var status = document.getElementById('cp-copy-status');
        copy.addEventListener('click', function () {
          var source = document.querySelector(copy.dataset.cpCopy);
          var text = source.value;
          var label = copy.querySelector('span');
          var done = function (ok) {
            label.textContent = ok ? 'Copied' : 'Select and copy';
            status.textContent = ok ? 'Copied the list to the clipboard.' : 'Could not copy. The list is selected; press Ctrl+C.';
            setTimeout(function () { label.textContent = 'Copy all'; }, 2000);
          };
          var fallback = function () {
            source.classList.remove('sr-only'); source.removeAttribute('aria-hidden'); source.removeAttribute('tabindex');
            source.select();
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            if (ok) { source.classList.add('sr-only'); source.setAttribute('aria-hidden', 'true'); source.tabIndex = -1; }
            done(ok);
          };
          if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(function () { done(true); }, fallback);
          } else { fallback(); }
        });
      }
    })();

    // capital hulls list: filter the rows by what was typed
    (function () {
      var box = document.getElementById('cp-cap-filter');
      if (!box) { return; }
      box.addEventListener('input', function () {
        var q = box.value.trim().toLowerCase();
        document.querySelectorAll('#cp-cap-table tbody tr').forEach(function (row) {
          row.hidden = q !== '' && row.textContent.toLowerCase().indexOf(q) < 0;
        });
      });
    })();
  </script>
@endpush
@include('custom-plugin::partials.menu-active')
