@extends('brainstormer.layouts.app')

@section('title', $snapshot['label'] . ' · Snapshot wiedzy')

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.knowledge.partials.subnav', ['knowledgeTab' => 'snapshoty'])

  <div class="mb-4 flex flex-wrap items-center gap-3">
    <h2 class="break-words text-lg font-semibold">{{ $snapshot['label'] }}</h2>
    @if ($intact)
      <span class="text-sm text-bs-success">✓ Integralność potwierdzona (SHA-256)</span>
    @else
      <span class="text-sm font-medium text-bs-danger">✕ Suma kontrolna niezgodna — snapshot mógł zostać naruszony</span>
    @endif
  </div>
  <p class="mb-6 text-bs-muted">Utworzony {{ get_date_from_gmt($snapshot['created_at'], 'Y-m-d H:i') }} przez {{ $snapshot['author'] }} · wpisów: {{ $snapshot['item_count'] }}. Pokazuje rewizje z chwili utworzenia — tylko do odczytu.</p>

  @php
    $groups = ['Wiedza' => $items];

    if ($strategy) {
      $gapIds = array_flip($strategy['gap_items'] ?? []);
      $contraIds = array_flip($strategy['contradiction_items'] ?? []);
      $groups = [
        'Zatwierdzona wiedza' => array_filter($items, fn ($r) => ! isset($gapIds[$r['item_uuid']]) && ! isset($contraIds[$r['item_uuid']])),
        'Braki (zatwierdzone)' => array_filter($items, fn ($r) => isset($gapIds[$r['item_uuid']])),
        'Sprzeczności (zatwierdzone jako jawne)' => array_filter($items, fn ($r) => isset($contraIds[$r['item_uuid']])),
      ];
    }
  @endphp

  @if ($strategy)
    <x-bstorm.state type="partial" title="Snapshot do strategii" class="mb-6">
      Zawiera wyłącznie zatwierdzone rewizje wiedzy oraz przypiętą listę braków i sprzeczności. Odrzucone propozycje nie są uwzględnione.
      @if (! $strategy['intact'])<strong class="text-bs-danger">✕ Suma kontrolna listy braków niezgodna.</strong>@else ✓ Lista braków i sprzeczności: suma SHA-256 zgodna.@endif
      @if (($strategy['pending_review'] ?? 0) > 0) W chwili utworzenia {{ $strategy['pending_review'] }} propozycji syntezy czekało na przegląd (nieuwzględnione).@endif
      FigJam: wymiana plikowa, live niezweryfikowana.
    </x-bstorm.state>
  @endif

  @foreach ($groups as $heading => $group)
    @if ($strategy)
      <h3 class="mb-3 mt-6 text-lg font-semibold">{{ $heading }} <span class="text-bs-muted">({{ count($group) }})</span></h3>
      @if (! $group)<p class="text-sm text-bs-muted">Brak.</p>@endif
    @endif
  <ul class="flex flex-col gap-3">
    @foreach ($group as $rev)
      <li class="min-w-0 bs-glass rounded-bs-card p-4">
        <p class="text-sm text-bs-muted">{{ $catalog['categories'][$rev['category']] ?? $rev['category'] }} · rewizja {{ $rev['revision_no'] }}</p>
        <{{ $strategy ? 'h4' : 'h3' }} class="mt-1 break-words font-semibold">{{ $rev['title'] }}</{{ $strategy ? 'h4' : 'h3' }}>
        <div class="mt-2 text-sm">
          <span class="inline-flex items-center rounded-full border border-bs-border-strong px-2.5 py-0.5 font-medium">{{ $catalog['types'][$rev['type']] ?? $rev['type'] }}</span>
          @if ($rev['evidence'] !== 'sourced')<span class="ml-2 font-medium text-bs-warning">⚠ Brak evidence</span>@endif
        </div>
        <div class="mt-2 whitespace-pre-line break-words">{{ $rev['body'] }}</div>
        @if ((int) $rev['approved_revision_id'] !== (int) $rev['id'])
          <p class="mt-3 text-sm text-bs-info">◑ Wiedza zmieniła się po utworzeniu snapshotu —
            <a href="{{ $knowledgeBase }}/{{ $rev['item_uuid'] }}/porownaj?od={{ $rev['revision_no'] }}" class="underline underline-offset-2">porównaj z bieżącą</a>.</p>
        @endif
      </li>
    @endforeach
  </ul>
  @endforeach

  @if ($strategy)
    <h3 class="mb-3 mt-6 text-lg font-semibold">Pytania uzupełniające <span class="text-bs-muted">({{ count($strategy['followups'] ?? []) }})</span></h3>
    @if ($strategy['followups'] ?? [])
      <ul class="list-disc space-y-1 pl-5">
        @foreach ($strategy['followups'] as $f)
          <li class="break-words">{{ $f['title'] }} <span class="text-sm text-bs-muted">· {{ $catalog['categories'][$f['category']] ?? $f['category'] }}</span></li>
        @endforeach
      </ul>
    @else
      <p class="text-sm text-bs-muted">Brak.</p>
    @endif

    <h3 class="mb-3 mt-6 text-lg font-semibold">Nierozstrzygnięte sprzeczności i konflikty źródeł <span class="text-bs-muted">({{ count($strategy['unresolved_contradictions'] ?? []) + count($strategy['open_conflicts'] ?? []) }})</span></h3>
    @if (($strategy['unresolved_contradictions'] ?? []) || ($strategy['open_conflicts'] ?? []))
      <ul class="flex flex-col gap-3">
        @foreach ($strategy['unresolved_contradictions'] ?? [] as $c)
          <li class="min-w-0 rounded-xl border border-bs-warning bg-bs-surface p-4">
            <p class="font-semibold break-words"><span aria-hidden="true">⚠</span> {{ $c['title'] }}</p>
            <p class="mt-1 whitespace-pre-line break-words text-sm">{{ $c['body'] }}</p>
            <p class="mt-1 text-sm text-bs-muted">Propozycja syntezy czekała na przegląd — nie jest wiedzą, ale strategia nie może jej pominąć.</p>
          </li>
        @endforeach
        @foreach ($strategy['open_conflicts'] ?? [] as $c)
          <li class="min-w-0 rounded-xl border border-bs-warning bg-bs-surface p-4">
            <p class="break-words"><span aria-hidden="true">⚠</span> Konflikt źródeł: {{ $c['description'] }}</p>
          </li>
        @endforeach
      </ul>
    @else
      <p class="text-sm text-bs-muted">Brak.</p>
    @endif
  @endif
@endsection
