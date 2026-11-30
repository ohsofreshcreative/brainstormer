@extends('brainstormer.layouts.app')

@section('title', 'Propozycje AI · ' . $doc['title'])

@php
  $docBase = $strategyBase . '/' . $doc['uuid'];
  $runBase = $docBase . '/generowanie/' . $run['uuid'];
  $status = $run['job_status'] === 'missing' ? $run['status'] : $run['job_status'];
  $pendingCount = count(array_filter($proposals, fn ($p) => $p['status'] === 'pending'));
  $flagLabels = [
    'persona_downgraded' => 'Persona deklarowana jako wynik badań opiera się na hipotezach — oznaczona jako proto-persona',
    'block_without_source' => 'Część bloków nie ma odwołań do wiedzy (założenia)',
    'possible_injection' => 'Podejrzana treść (możliwa próba wstrzyknięcia poleceń) — nic nie zostało wykonane',
    'url_removed' => 'Usunięto adresy URL z treści',
  ];
  $outcomeLabels = ['accepted' => 'zastosowano', 'already' => 'już zapisane wcześniej', 'conflict' => 'konflikt — sekcja zmieniła się od zlecenia, nic nie nadpisano', 'decided' => 'już rozstrzygnięta', 'duplicate' => 'pominięta — inna propozycja tej sekcji w tej samej decyzji'];
  $sectionLabel = ($run['params_data']['section'] ?? '') === 'all' ? 'Cały raport' : ($titles[$run['params_data']['section'] ?? ''] ?? 'Sekcja');
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4 text-sm"><a href="{{ $docBase }}" class="text-bs-link underline underline-offset-2">← {{ $doc['title'] }}</a></p>

  <x-bstorm.page-header :title="'Propozycje: ' . $sectionLabel" :eyebrow="$typeLabel . ' · podgląd i akceptacja'" class="!mb-4">
    <x-slot:meta>
      <x-bstorm.status :status="$run['mode']" />
      <x-bstorm.status :status="$status" />
      <span class="text-sm text-bs-muted">{{ $run['prompt_id'] }} v{{ $run['prompt_version'] }} · schemat {{ $run['schema_version'] }} · snapshot „{{ $run['snapshot_label'] }}”</span>
    </x-slot:meta>
  </x-bstorm.page-header>

  @if ($outcomes)
    <div role="status" class="mb-6 bs-glass rounded-bs-card p-4">
      <p class="font-semibold">Wynik decyzji</p>
      <ul class="mt-1 list-disc pl-5 text-sm">
        @foreach ($proposals as $p)
          @if (isset($outcomes[$p['uuid']]))
            <li class="break-words">{{ $titles[$p['payload_data']['section_key']] ?? $p['payload_data']['section_key'] }}: {{ $outcomeLabels[$outcomes[$p['uuid']]] ?? $outcomes[$p['uuid']] }}</li>
          @endif
        @endforeach
      </ul>
    </div>
  @endif

  @if (in_array($status, ['queued', 'running'], true))
    <x-bstorm.state type="loading" :title="$status === 'queued' ? 'Generowanie w kolejce' : 'Generowanie w toku'" live>
      Status pochodzi z bazy (job {{ $run['job_status'] }}, próba {{ (int) $run['attempts'] }} z {{ (int) $run['max_attempts'] }}). Propozycje pojawią się po zakończeniu — dokument się nie zmienia.
      <x-slot:actions>
        <x-bstorm.button :href="$runBase" variant="secondary" size="sm">Odśwież status</x-bstorm.button>
        <x-bstorm.button :href="$projectBase . '/ai/' . $run['uuid']" variant="ghost" size="sm">Szczegóły przebiegu (anulowanie)</x-bstorm.button>
      </x-slot:actions>
    </x-bstorm.state>
  @elseif (in_array($status, ['failed', 'cancelled'], true))
    <x-bstorm.state type="error" :title="$status === 'failed' ? 'Generowanie nie powiodło się' : 'Generowanie anulowano'" live>
      {{ $run['error_message'] ?: 'Brak propozycji.' }} Odpowiedź odrzucono bez zapisu — dokument pozostał bez zmian.
      <x-slot:actions>
        <x-bstorm.button :href="$projectBase . '/ai/' . $run['uuid']" variant="secondary" size="sm">Szczegóły i ponowienie</x-bstorm.button>
      </x-slot:actions>
    </x-bstorm.state>
  @elseif (! $proposals)
    <x-bstorm.state type="empty" title="Brak propozycji w tym przebiegu">{{ $run['error_message'] ?: 'Żadna sekcja nie przeszła kontroli.' }}</x-bstorm.state>
  @else
    @if ($run['error_message'])
      <x-bstorm.state type="partial" title="Część odpowiedzi odrzucono" class="mb-6">{{ $run['error_message'] }} Odrzucone elementy nie trafiły do propozycji.</x-bstorm.state>
    @endif

    @if ($canEdit && $pendingCount > 1)
      <form method="post" action="{{ $runBase }}" class="mb-6 flex flex-wrap items-center gap-3 bs-glass rounded-bs-card p-4">
        <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
        <input type="hidden" name="do" value="accept_all">
        <p class="min-w-0 flex-1 text-sm">Oczekujące propozycje: <strong>{{ $pendingCount }}</strong>. Akceptacja zbiorcza tworzy jedną rewizję dokumentu; sekcje zmienione od zlecenia zostaną pominięte jako konflikt.</p>
        <x-bstorm.button type="submit">Zastosuj wszystkie oczekujące</x-bstorm.button>
      </form>
    @endif

    <div class="flex flex-col gap-6">
      @foreach ($proposals as $p)
        @php
          $rv = $reviews[$p['uuid']];
          $key = $p['payload_data']['section_key'];
        @endphp
        <article id="p-{{ $p['uuid'] }}" aria-labelledby="p-{{ $p['uuid'] }}-h" class="min-w-0 scroll-mt-6 rounded-xl border border-bs-border bg-bs-workspace p-4">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <h2 id="p-{{ $p['uuid'] }}-h" class="break-words text-lg font-semibold">{{ $titles[$key] ?? $key }}</h2>
            <span class="flex flex-wrap gap-2"><x-bstorm.status :status="$p['mode']" /><x-bstorm.status :status="$p['status']" /></span>
          </div>
          <p class="mt-1 text-sm text-bs-muted">Propozycja do rewizji r{{ $p['payload_data']['base_revision_no'] ?? '?' }} · bieżąca rewizja dokumentu r{{ $doc['revision_no'] }} · pewność sekcji: {{ \App\Brainstormer\Strategy\Blocks::CONFIDENCE[$p['payload_data']['confidence']] ?? '' }}</p>

          @if ($p['flag_list'])
            <ul class="mt-2 flex flex-col gap-1 text-sm">
              @foreach ($p['flag_list'] as $flag)
                <li class="{{ $flag === 'possible_injection' ? 'text-bs-danger' : 'text-bs-warning' }}"><span aria-hidden="true">⚠ </span>{{ $flagLabels[$flag] ?? $flag }}</li>
              @endforeach
            </ul>
          @endif

          @if (in_array($p['status'], ['pending', 'conflict'], true) && $rv['changed_since'])
            <x-bstorm.state type="stale" :title="$p['status'] === 'conflict' ? 'Konflikt wersji — nic nie nadpisano' : 'Sekcja zmieniła się od zlecenia'" class="mt-3">
              Bieżąca treść sekcji różni się od tej, dla której powstała propozycja (np. ręczna poprawka albo inna zaakceptowana propozycja). Akceptacja zakończy się konfliktem — porównaj zmiany i zleć nową propozycję.
            </x-bstorm.state>
          @endif

          <details class="mt-3 rounded-lg border border-bs-border bg-bs-surface p-3" @if ($p['status'] === 'pending') open @endif>
            <summary class="min-h-11 cursor-pointer py-2 font-medium">Zmiany względem bieżącej treści sekcji</summary>
            <div class="mt-2">@include('brainstormer.knowledge.partials.diff', ['ops' => $rv['diff'], 'label' => 'Sekcja ' . ($titles[$key] ?? $key)])</div>
          </details>

          <div class="mt-3">
            @include('brainstormer.strategy.partials.section', ['section' => $rv['proposed'], 'readonly' => true, 'sectionHeading' => 'h3', 'stale' => [], 'docBase' => $docBase])
          </div>

          @if ($canEdit && $p['status'] === 'pending')
            <div class="mt-4 flex flex-wrap items-end gap-4">
              <form method="post" action="{{ $runBase }}">
                <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
                <input type="hidden" name="do" value="accept">
                <input type="hidden" name="proposal" value="{{ $p['uuid'] }}">
                <x-bstorm.button type="submit">Zastosuj w dokumencie<span class="sr-only"> — {{ $titles[$key] ?? $key }}</span></x-bstorm.button>
              </form>
              <form method="post" action="{{ $runBase }}" class="flex flex-wrap items-end gap-3">
                <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
                <input type="hidden" name="do" value="reject">
                <input type="hidden" name="proposal" value="{{ $p['uuid'] }}">
                <x-bstorm.field :id="'note-' . $p['uuid']" name="note" label="Powód odrzucenia (opcjonalnie)" maxlength="500" />
                <x-bstorm.button type="submit" variant="secondary">Odrzuć<span class="sr-only"> — {{ $titles[$key] ?? $key }}</span></x-bstorm.button>
              </form>
            </div>
          @elseif ($canEdit && $p['status'] === 'conflict')
            <div class="mt-4 flex flex-wrap items-end gap-4">
              <x-bstorm.button :href="$docBase . '?sekcja=' . $key . '#generuj'" variant="secondary">Zleć nową propozycję sekcji</x-bstorm.button>
              <form method="post" action="{{ $runBase }}" class="flex flex-wrap items-end gap-3">
                <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
                <input type="hidden" name="do" value="reject">
                <input type="hidden" name="proposal" value="{{ $p['uuid'] }}">
                <x-bstorm.button type="submit" variant="ghost">Odrzuć propozycję<span class="sr-only"> — {{ $titles[$key] ?? $key }}</span></x-bstorm.button>
              </form>
            </div>
          @elseif ($p['status'] === 'accepted')
            <p class="mt-3 text-sm text-bs-success"><span aria-hidden="true">✓ </span>Zastosowano {{ $p['decided_at'] ? get_date_from_gmt($p['decided_at'], 'Y-m-d H:i') : '' }}.</p>
          @elseif ($p['status'] === 'rejected')
            <p class="mt-3 text-sm text-bs-muted">Odrzucono{{ $p['decision_note'] ? ': ' . $p['decision_note'] : '.' }} Dokument bez zmian.</p>
          @endif
        </article>
      @endforeach
    </div>
  @endif
@endsection
