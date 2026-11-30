@props(['paging', 'label' => 'Stronicowanie listy'])

{{-- Licznik „X–Y z N” zawsze, linki tylko przy więcej niż jednej stronie; pozostałe parametry adresu (filtry) zachowane. --}}
@php
  $link = fn (int $n) => esc_url(add_query_arg($paging['param'], $n > 1 ? $n : false));
@endphp
<div {{ $attributes->merge(['class' => 'flex flex-wrap items-center justify-between gap-3 text-sm text-bs-muted']) }}>
  <p aria-live="polite">Pokazano {{ $paging['from'] }}–{{ $paging['to'] }} z {{ $paging['total'] }}</p>
  @if ($paging['pages'] > 1)
    <nav aria-label="{{ $label }}" class="flex flex-wrap items-center gap-2">
      @if ($paging['page'] > 1)
        <a href="{!! $link($paging['page'] - 1) !!}" rel="prev" class="inline-flex min-h-11 items-center rounded-lg border border-bs-border bg-bs-surface px-3 font-medium text-bs-text hover:border-bs-accent">← Poprzednia</a>
      @endif
      <span aria-current="page">Strona {{ $paging['page'] }} z {{ $paging['pages'] }}</span>
      @if ($paging['page'] < $paging['pages'])
        <a href="{!! $link($paging['page'] + 1) !!}" rel="next" class="inline-flex min-h-11 items-center rounded-lg border border-bs-border bg-bs-surface px-3 font-medium text-bs-text hover:border-bs-accent">Następna →</a>
      @endif
    </nav>
  @endif
</div>
