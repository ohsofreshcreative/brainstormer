@props([
  'variant' => 'primary',
  'href' => null,
  'type' => 'button',
  'size' => 'md',
  'unavailable' => null,
])

{{-- unavailable: tekst wyjaśnienia — akcja niegotowa jest widoczna, ale nieaktywna (aria-disabled) --}}
@php
  $variants = [
    'primary' => 'bs-glow bg-bs-accent text-white hover:bg-bs-accent-hover',
    'secondary' => 'bs-glass text-bs-text hover:border-bs-accent',
    'ghost' => 'text-bs-link hover:bg-bs-accent-soft',
    'dark' => 'bg-bs-dark text-white hover:bg-bs-accent',
    'danger' => 'bg-bs-danger text-white hover:opacity-90',
  ];
  $sizes = ['sm' => 'min-h-9 px-3 text-sm', 'md' => 'min-h-11 px-4'];
  $classes = 'inline-flex items-center justify-center gap-2 rounded-bs-control font-medium transition ' . ($variants[$variant] ?? $variants['primary']) . ' ' . ($sizes[$size] ?? $sizes['md']);
  $reasonId = $unavailable ? 'bs-why-' . substr(md5($unavailable . $slot), 0, 8) : null;
@endphp

@if ($unavailable)
  <span class="inline-flex flex-col items-start gap-1">
    <button type="button" aria-disabled="true" aria-describedby="{{ $reasonId }}" {{ $attributes->merge(['class' => $classes . ' cursor-not-allowed opacity-60']) }}>{{ $slot }}</button>
    <span id="{{ $reasonId }}" class="text-xs text-bs-muted">{{ $unavailable }}</span>
  </span>
@elseif ($href)
  <a href="{{ $href }}" {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</a>
@else
  <button type="{{ $type }}" {{ $attributes->merge(['class' => $classes . ' disabled:cursor-not-allowed disabled:opacity-60']) }}>{{ $slot }}</button>
@endif
