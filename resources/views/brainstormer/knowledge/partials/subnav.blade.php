{{-- Podnawigacja modułu Wiedza --}}
@php
  $links = [
    'wpisy' => ['Wpisy', $knowledgeBase],
    'konflikty' => ['Konflikty źródeł', $knowledgeBase . '/konflikty'],
    'snapshoty' => ['Snapshoty', $knowledgeBase . '/snapshoty'],
  ];
@endphp

<nav aria-label="Moduł Wiedza" class="mb-6 flex flex-wrap items-center justify-between gap-3">
  <ul class="flex flex-wrap gap-2">
    @foreach ($links as $key => [$label, $url])
      <li>
        <a href="{{ $url }}" @if (($knowledgeTab ?? '') === $key) aria-current="page" @endif
          class="inline-flex min-h-11 items-center rounded-lg border border-bs-border bg-bs-surface px-3 font-medium text-bs-text hover:border-bs-accent aria-[current=page]:border-bs-accent aria-[current=page]:bg-bs-accent-soft">{{ $label }}</a>
      </li>
    @endforeach
  </ul>
  @if ($canEdit && ($knowledgeTab ?? '') === 'wpisy')
    <x-bstorm.button :href="$knowledgeBase . '/nowy'">Nowy wpis</x-bstorm.button>
  @endif
</nav>
