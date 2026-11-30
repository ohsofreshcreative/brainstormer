@extends('brainstormer.layouts.app')

@section('title', $doc['title'] . ' · ' . $typeLabel)

@php
  $docBase = $strategyBase . '/' . $doc['uuid'];
  $content = $doc['content'];
  $sectionOptions = ['all' => 'Cały raport (wszystkie sekcje)'] + \App\Brainstormer\Strategy\Template::titles($template);
  $snapshotOptions = collect($snapshots)->mapWithKeys(fn ($s) => [$s['uuid'] => (($s['purpose'] ?? '') === 'strategy' ? '◆ do strategii · ' : '') . $s['label'] . ' · ' . get_date_from_gmt($s['created_at'], 'Y-m-d H:i') . ($s['uuid'] === $doc['snapshot_uuid'] ? ' (snapshot raportu)' : '')])->all();
  $canGenerate = in_array($ai['state'], ['fixture', 'live'], true);
  $runStatus = fn ($r) => $r['job_status'] === 'missing' ? $r['status'] : $r['job_status'];
  $staleCount = count($stale);
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4 text-sm"><a href="{{ $strategyBase }}" class="text-bs-link underline underline-offset-2">← {{ $typePlural }}</a></p>

  <div class="mb-6 bs-glass rounded-bs-card p-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <p class="text-sm font-medium text-bs-muted">{{ $typeLabel }} · dokument</p>
        <h2 class="break-words text-xl font-bold">{{ $doc['title'] }}</h2>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <x-bstorm.button :href="$docBase . '/edytor'" size="sm">{{ ($canEdit ?? false) ? 'Otwórz edytor plansz' : 'Przeglądaj plansze' }}</x-bstorm.button>
        <x-bstorm.status :status="$doc['status']" />
        @if ($staleCount)<x-bstorm.status status="stale" :label="'Nieaktualne sekcje: ' . $staleCount" />@endif
      </div>
    </div>
    <dl class="mt-4 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2 lg:grid-cols-3">
      <div class="min-w-0"><dt class="text-bs-muted">Rewizja</dt><dd><a href="{{ $docBase }}/historia" class="text-bs-link underline underline-offset-2">r{{ $doc['revision_no'] }}</a> · {{ \App\Brainstormer\Strategy\DocumentService::ORIGINS[$doc['revision_origin']] ?? $doc['revision_origin'] }}</dd></div>
      <div class="min-w-0"><dt class="text-bs-muted">Snapshot wiedzy</dt><dd class="break-words"><a href="{{ $projectBase }}/wiedza/snapshoty/{{ $doc['snapshot_uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $doc['snapshot_label'] }}</a>@if ($doc['snapshot_purpose'] === 'strategy') · do strategii @endif</dd></div>
      <div class="min-w-0"><dt class="text-bs-muted">Szablon i schemat</dt><dd class="break-words">{{ $doc['template_id'] }} v{{ $doc['template_version'] }} · {{ $doc['schema_version'] }}</dd></div>
      <div class="min-w-0"><dt class="text-bs-muted">Ostatnia zmiana</dt><dd class="break-words">{{ $doc['author'] }}, {{ get_date_from_gmt($doc['updated_at'], 'Y-m-d H:i') }}</dd></div>
      <div class="min-w-0"><dt class="text-bs-muted">Format</dt><dd>Plansze poziome 16:9 · <a href="{{ $docBase }}/edytor" class="text-bs-link underline underline-offset-2" data-bs-open-editor>edytor plansz</a> · <a href="{{ $docBase }}/eksport" class="text-bs-link underline underline-offset-2">eksport PDF</a></dd></div>
    </dl>
    @if ($newerSnapshot)
      <x-bstorm.state type="stale" title="Dostępny nowszy snapshot wiedzy" class="mt-4">
        „{{ $newerSnapshot['label'] }}” ({{ get_date_from_gmt($newerSnapshot['created_at'], 'Y-m-d H:i') }}). Raport się nie zmienia sam — wybierz ten snapshot przy generowaniu propozycji.
      </x-bstorm.state>
    @endif
  </div>

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,4fr)]">
    <nav aria-label="Sekcje raportu" class="min-w-0 xl:sticky xl:top-6 xl:self-start">
      <ol class="flex flex-col gap-1">
        <li><a href="#okladka" class="flex min-h-11 items-center gap-2 rounded-lg px-2 hover:bg-bs-surface"><span class="font-semibold text-bs-link">00</span><span>Okładka</span></a></li>
        @foreach ($content['sections'] as $section)
          @php $empty = \App\Brainstormer\Strategy\Blocks::flatten($section) === []; @endphp
          <li>
            <a href="#s-{{ $section['key'] }}" class="flex min-h-11 items-center gap-2 rounded-lg px-2 hover:bg-bs-surface">
              <span class="font-semibold text-bs-link">{{ str_pad($loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
              <span class="min-w-0 break-words">{{ $section['title'] }}</span>
              @if (isset($stale[$section['key']]))<span class="ml-auto text-bs-warning" title="Nieaktualna"><span aria-hidden="true">↻</span><span class="sr-only">(nieaktualna)</span></span>
              @elseif ($empty)<span class="ml-auto text-bs-muted" title="Brak treści"><span aria-hidden="true">○</span><span class="sr-only">(brak treści)</span></span>@endif
            </a>
          </li>
        @endforeach
      </ol>
    </nav>

    <div class="flex min-w-0 flex-col gap-6">
      @include('brainstormer.ai.partials.config', ['ai' => $ai])

      <x-bstorm.card title="Generowanie propozycji" id="generuj" class="scroll-mt-6">
        <p class="mb-3 text-sm text-bs-muted">AI proponuje treść całego raportu albo jednej sekcji wyłącznie z wybranego snapshotu (zatwierdzona wiedza; bez materiałów). Propozycje trafiają do podglądu — dokument zmienia się dopiero po akceptacji, a sekcja zmieniona w międzyczasie nie zostanie nadpisana.</p>
        @if (! $canEdit)
          <p class="text-sm text-bs-muted">Generowanie i akceptacja wymagają roli edytora.</p>
        @elseif (! $canGenerate)
          <x-bstorm.button unavailable="Generowanie niedostępne: AI jest wyłączone lub nieskonfigurowane (szczegóły wyżej).">Zleć propozycję</x-bstorm.button>
        @else
          <form method="post" action="{{ $docBase }}" class="grid gap-4 md:grid-cols-2">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="do" value="generate">
            <input type="hidden" name="request_token" value="{{ $requestToken }}">
            <x-bstorm.field :id="$docType . '-gen-section'" name="section" label="Zakres" type="select" :options="$sectionOptions" :selected="$old['section']" :error="$formErrors['section'] ?? null" />
            <x-bstorm.field :id="$docType . '-gen-snapshot'" name="snapshot" label="Snapshot wiedzy" type="select" :options="$snapshotOptions" :selected="$old['snapshot']" :error="$formErrors['snapshot'] ?? null" />
            <div class="md:col-span-2"><x-bstorm.button type="submit">Zleć propozycję</x-bstorm.button></div>
          </form>
        @endif
      </x-bstorm.card>

      <x-bstorm.card title="Propozycje i generowania" id="propozycje" class="scroll-mt-6">
        @if ($runs)
          <ul class="flex flex-col divide-y divide-bs-border">
            @foreach ($runs as $r)
              <li class="flex min-w-0 flex-wrap items-center justify-between gap-2 py-3">
                <div class="min-w-0">
                  <a href="{{ $docBase }}/generowanie/{{ $r['uuid'] }}" class="break-words font-medium text-bs-link underline underline-offset-2">{{ ($r['params_data']['section'] ?? '') === 'all' ? 'Cały raport' : ($sectionOptions[$r['params_data']['section'] ?? ''] ?? 'Sekcja') }}</a>
                  <p class="break-words text-sm text-bs-muted">{{ get_date_from_gmt($r['created_at'], 'Y-m-d H:i') }} · {{ $r['prompt_id'] }} v{{ $r['prompt_version'] }} · snapshot „{{ $r['snapshot_label'] }}” · propozycji: {{ (int) $r['proposal_count'] }}</p>
                </div>
                <span class="flex flex-wrap gap-2"><x-bstorm.status :status="$r['mode']" /><x-bstorm.status :status="$runStatus($r)" /></span>
              </li>
            @endforeach
          </ul>
        @else
          <x-bstorm.state type="empty" title="Jeszcze nie zlecono generowania">Zlecone propozycje pojawią się tutaj ze statusem z bazy.</x-bstorm.state>
        @endif
      </x-bstorm.card>

      <section id="okladka" aria-labelledby="okladka-h" class="min-w-0 scroll-mt-6 rounded-xl border border-bs-border bg-bs-sidebar p-5 text-white">
        <h3 id="okladka-h" class="text-sm font-medium opacity-80">Okładka · plansza 16:9</h3>
        <p class="mt-2 break-words text-2xl font-bold">{{ $content['cover']['title'] }}</p>
        @foreach ($content['cover']['blocks'] as $block)
          <p class="mt-2 whitespace-pre-line break-words opacity-90">{{ $block['text'] ?? '' }}</p>
        @endforeach
      </section>

      @foreach ($content['sections'] as $section)
        @include('brainstormer.strategy.partials.section', [
          'section' => $section,
          'templateSection' => \App\Brainstormer\Strategy\Template::section($template, $section['key']),
          'stale' => $stale[$section['key']] ?? [],
          'pendingCount' => $pending[$section['key']] ?? 0,
          'sectionHeading' => 'h3',
          'docBase' => $docBase,
        ])
      @endforeach
    </div>
  </div>
@endsection
