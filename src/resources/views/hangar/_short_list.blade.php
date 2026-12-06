{{-- A copyable "name quantity" list for one tab of the shortfall card --}}
<div class="d-flex mb-2">
  <button type="button" class="btn btn-sm btn-primary ml-auto cp-short-copy" data-cp-copy="#{{ $id }}"><i class="far fa-copy mr-1" aria-hidden="true"></i><span>Copy all</span></button>
</div>
<label for="{{ $id }}" class="sr-only">{{ $label }}</label>
<textarea id="{{ $id }}" class="form-control cp-short-text" readonly rows="{{ min(12, max(4, substr_count($text, "\n") + 1)) }}">{{ $text }}</textarea>
