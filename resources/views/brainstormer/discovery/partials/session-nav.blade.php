{{-- Nagłówek sesji Discovery + podnawigacja (Przygotowanie / Warsztat / Eksport / FigJam) --}}
@php
  $sessionBase = $projectBase . '/discovery/' . $session['uuid'];
  $links = [
    'przygotowanie' => ['Przygotowanie', $sessionBase],
    'warsztat' => ['Warsztat', $sessionBase . '/warsztat'],
    'eksport' => ['Eksport', $sessionBase . '/eksport'],
    'figjam' => ['FigJam', $sessionBase . '/figjam'],
  ];
@endphp

<p class="mb-2"><a href="{{ $projectBase }}/discovery" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Sesje Discovery</a></p>

<div class="mb-4 flex flex-wrap items-start justify-between gap-3">
  <div class="min-w-0">
    <h2 class="break-words text-xl font-bold">{{ $session['title'] }}</h2>
    <p class="mt-1 flex flex-wrap items-center gap-2 text-sm text-bs-muted">
      <x-bstorm.status :status="$session['set_approved'] ? $session['status'] : 'draft'" :label="$session['set_approved'] ? null : 'Szkic — zestaw niezatwierdzony'" />
      <span>wersja zestawu {{ $session['set_version'] }}</span>
      @if ($session['set_approved'])
        <span>· zatwierdził(a) {{ $session['approved_by_name'] }}, {{ get_date_from_gmt($session['approved_at'], 'Y-m-d H:i') }}</span>
      @endif
      @if ($session['source_session_uuid'])
        <span>· kopia sesji <a href="{{ $projectBase }}/discovery/{{ $session['source_session_uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $session['source_session_title'] }}</a>{{ $session['copied_answers'] ? ' (z odpowiedziami)' : ' (bez odpowiedzi)' }}</span>
      @endif
    </p>
  </div>
</div>

@if ($session['changed_after_approval'])
  <x-bstorm.state type="stale" title="Zestaw zmienił się po zatwierdzeniu" class="mb-4">
    Zatwierdzono wersję {{ $session['approved_set_version'] }}, bieżąca to {{ $session['set_version'] }}. Eksport wymaga ponownego zatwierdzenia zestawu.
  </x-bstorm.state>
@endif

<nav aria-label="Sesja Discovery" class="mb-6">
  <ul class="flex flex-wrap gap-2">
    @foreach ($links as $key => [$label, $url])
      <li>
        <a href="{{ $url }}" @if ($sessionTab === $key) aria-current="page" @endif
          class="inline-flex min-h-11 items-center rounded-lg border border-bs-border bg-bs-surface px-3 font-medium text-bs-text hover:border-bs-accent aria-[current=page]:border-bs-accent aria-[current=page]:bg-bs-accent-soft">{{ $label }}</a>
      </li>
    @endforeach
  </ul>
</nav>
