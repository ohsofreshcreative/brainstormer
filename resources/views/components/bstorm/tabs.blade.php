@props(['id', 'tabs' => [], 'label'])

{{-- Zakładki ARIA; treść paneli w nazwanych slotach o kluczach z $tabs. Obsługa klawiatury: resources/js/brainstormer.js --}}
<div {{ $attributes->merge(['class' => 'min-w-0']) }}>
  <div role="tablist" aria-label="{{ $label }}" class="flex gap-1 overflow-x-auto border-b border-bs-border">
    @foreach ($tabs as $key => $title)
      <button type="button" role="tab" id="{{ $id }}-tab-{{ $key }}" aria-controls="{{ $id }}-panel-{{ $key }}"
        aria-selected="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? 0 : -1 }}"
        class="-mb-px min-h-11 shrink-0 border-b-2 border-transparent px-3 font-medium text-bs-muted aria-selected:border-bs-accent aria-selected:text-bs-text">
        {{ $title }}
      </button>
    @endforeach
  </div>

  @foreach ($tabs as $key => $title)
    <div role="tabpanel" id="{{ $id }}-panel-{{ $key }}" aria-labelledby="{{ $id }}-tab-{{ $key }}" tabindex="0" class="pt-4" @unless ($loop->first) hidden @endunless>
      {{ ${$key} ?? '' }}
    </div>
  @endforeach
</div>
