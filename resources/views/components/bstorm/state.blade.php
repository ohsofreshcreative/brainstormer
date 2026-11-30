@props(['type' => 'empty', 'title', 'live' => false])

{{-- Stany widoku: loading / empty / success / error / partial / stale / unconfigured / forbidden --}}
@php
  $map = [
    'loading' => ['◌', 'border-bs-border bg-bs-surface', 'status'],
    'empty' => ['○', 'border-dashed border-bs-border-strong bg-bs-surface', null],
    'success' => ['✓', 'border-bs-success bg-bs-success-soft', 'status'],
    'error' => ['✕', 'border-bs-danger bg-bs-danger-soft', 'alert'],
    'partial' => ['◑', 'border-bs-info bg-bs-info-soft', null],
    'stale' => ['↻', 'border-bs-warning bg-bs-warning-soft', null],
    'unconfigured' => ['⚙', 'border-bs-border-strong bg-bs-workspace', null],
    'forbidden' => ['■', 'border-bs-danger bg-bs-surface', null],
  ];
  [$icon, $classes, $role] = $map[$type] ?? $map['empty'];
@endphp

<div {{ $attributes->merge(['class' => 'flex min-w-0 gap-4 rounded-xl border p-5 ' . $classes]) }}
  data-state="{{ $type }}"
  @if ($live && $role) role="{{ $role }}" @endif
  @if ($type === 'loading') aria-busy="true" @endif>
  <span aria-hidden="true" class="text-2xl leading-none">{{ $icon }}</span>
  <div class="min-w-0">
    <p class="break-words font-semibold">{{ $title }}</p>
    <div class="mt-1 break-words text-bs-muted">{{ $slot }}</div>
    @isset($actions)
      <div class="mt-3 flex flex-wrap gap-3">{{ $actions }}</div>
    @endisset
  </div>
</div>
