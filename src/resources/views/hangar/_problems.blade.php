{{-- Ships to fix for a list of fit groups, cut into pages of ships. Without script every page shows. --}}
@php
  $View = \Goemktg\Seat\SeatCustomPlugin\Conformance\HangarReport::class;
  $perPage = 10;
  $pages = $View::pages($groups, $perPage);
  $shipCount = array_sum(array_map(static fn (array $group): int => count($group['problems']), $groups));
@endphp
<div class="cp-paged">
  @foreach($pages as $i => $page)
    <div class="cp-page" id="{{ $key }}-p{{ $i + 1 }}" tabindex="-1" @if($i > 0) data-cp-hidden @endif
         @if(count($pages) > 1) aria-label="Ships {{ $i * $perPage + 1 }} to {{ min($shipCount, ($i + 1) * $perPage) }} of {{ $shipCount }}" role="group" @endif>
      @foreach($page as $group)
        @php($fit = $group['fit'])
        @php($parts = $View::headingParts($names[$fit->shipTypeId] ?? null, $showDoctrine ? $fit->doctrine : '', $fit->name))
        <details class="cp-fit" data-cp-fit="{{ $fit->id }}" open>
        <summary class="cp-group cp-fit-head">
          <span class="cp-fit-name">{{ $fit->name }}</span>
          <small class="text-muted">
            @foreach($parts as $part){{ $part }} · @endforeach{{ $group['needFix'] }} of {{ $group['named'] }} need fixing
            @if($group['continued'])<span class="font-italic">(continued)</span>@endif
          </small>
          @if($group['divisions'] !== [])
            <span class="badge badge-light cp-chip cp-num">@foreach($group['divisions'] as $division => $count)@if(! $loop->first) · @endif Div {{ $division }}: {{ $count }}@endforeach</span>
          @endif
          @if($group['duplicates'] !== [])
            <span class="badge badge-danger cp-chip" title="More than one ship of this fit carries the same number in its name">{{ count($group['duplicates']) }} duplicate {{ count($group['duplicates']) === 1 ? 'number' : 'numbers' }}</span>
          @endif
          @if($group['toAdd'] > 0)
            <span class="badge badge-danger cp-chip">{{ $group['toAdd'] }} {{ $group['toAdd'] === 1 ? 'item' : 'items' }} to add</span>
          @endif
        </summary>
        <div class="cp-fit-body">
        @foreach($group['problems'] as $problem)
          @php($ship = $problem['ship'])
          @php($match = $problem['match'])
          <div class="cp-ship">
            <div class="d-flex flex-wrap align-items-baseline mb-1">
              <strong class="cp-num mr-2" title="{{ $problem['number'] !== null ? 'The number in this ship\'s name: ' . $ship->name : 'The name has no number: ' . $ship->name }}">
                {{ $ship->division !== null ? 'Div ' . $ship->division . ' · ' : '' }}{!! $problem['number'] !== null ? '#' . e($problem['number']) : '<span class="text-muted font-weight-normal">no number</span>' !!}
              </strong>
              @isset($stagingName)<span class="text-muted small mr-2">{{ $stagingName }}</span>@endisset
              @if($problem['duplicate'] !== null)
                <span class="badge badge-danger mr-1" title="{{ $problem['duplicate']['count'] }} ships of this fit are numbered #{{ $problem['number'] }}">Duplicate #{{ $problem['number'] }} ({{ $problem['duplicate']['count'] }} ships)</span>
                <span class="small text-danger mr-2">Found in: {{ $View::placesText($problem['duplicate']['divisions']) }}</span>
              @endif
              <span class="text-muted small mr-2 w-100">{{ $problem['number'] !== null ? 'Number from the ship name' : 'Not numbered: the ship name has no "| number" ending' }} ("{{ $ship->name }}")</span>
              @if($match->itemsToAdd() > 0)
                <span class="badge badge-danger mr-1">{{ $match->itemsToAdd() }} {{ $match->itemsToAdd() === 1 ? 'item' : 'items' }} to add</span>
              @endif
              @if($match->itemsToRemove() > 0)
                <span class="badge badge-warning mr-1">{{ $match->itemsToRemove() }} {{ $match->itemsToRemove() === 1 ? 'item' : 'items' }} to remove</span>
              @endif
            </div>
            @include('custom-plugin::hangar._diff', ['match' => $match, 'names' => $names])
          </div>
        @endforeach
        </div>
        </details>
      @endforeach
    </div>
  @endforeach
  @if(count($pages) > 1)
    <nav class="cp-pager" aria-label="Pages of {{ $label }}">
      <ul class="pagination pagination-sm flex-wrap mb-0">
        @foreach($pages as $i => $page)
          <li class="page-item {{ $i === 0 ? 'active' : '' }}">
            <a class="page-link" href="#{{ $key }}-p{{ $i + 1 }}" data-cp-page @if($i === 0) aria-current="page" @endif>
              <span class="sr-only">Page </span>{{ $i + 1 }}
            </a>
          </li>
        @endforeach
      </ul>
    </nav>
  @endif
</div>
