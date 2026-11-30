@extends('brainstormer.layouts.app')

@section('title', 'Wiedza · ' . $project['name'])

@php
  $grouped = collect($items)->groupBy('category');
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.knowledge.partials.subnav', ['knowledgeTab' => 'wpisy'])

  <p class="mb-4 max-w-3xl text-bs-muted">
    Wspólna wiedza dla raportów UX i marketingowego. Każda zmiana tworzy nową rewizję do przeglądu; raporty korzystają wyłącznie z rewizji zatwierdzonych.
    Fakt wymaga źródła, a ocena pewności jest subiektywna — nie zastępuje dowodu ani przeglądu.
  </p>

  <dl class="mb-6 flex flex-wrap gap-3">
    @foreach ($catalog['statuses'] as $key => $label)
      <div class="rounded-lg border border-bs-border bg-bs-surface px-4 py-2">
        <dt class="text-sm text-bs-muted">{{ $label }}</dt>
        <dd class="text-lg font-semibold">{{ $counts[$key] ?? 0 }}</dd>
      </div>
    @endforeach
  </dl>

  @if ($openConflicts)
    <x-bstorm.state type="stale" title="Nierozstrzygnięte konflikty źródeł: {{ count($openConflicts) }}" class="mb-4">
      Wpisy w konflikcie nie mogą zostać zatwierdzone. <a href="{{ $knowledgeBase }}/konflikty" class="font-medium text-bs-link underline underline-offset-2">Przejdź do konfliktów</a>
    </x-bstorm.state>
  @endif

  @if ($pendingEdits)
    <x-bstorm.state type="partial" title="Odłożone zapisy po konflikcie edycji: {{ count($pendingEdits) }}" class="mb-4">
      Te wersje nie nadpisały zmian innych osób i czekają na decyzję.
      <ul class="mt-2 list-disc pl-5">
        @foreach ($pendingEdits as $pending)
          <li><a href="{{ $knowledgeBase }}/{{ $pending['item_uuid'] }}/odlozone/{{ $pending['uuid'] }}" class="text-bs-link underline underline-offset-2">Wersja: {{ $pending['author'] }}, {{ get_date_from_gmt($pending['created_at'], 'Y-m-d H:i') }}</a></li>
        @endforeach
      </ul>
    </x-bstorm.state>
  @endif

  @if ($staleMarks)
    <x-bstorm.state type="stale" title="Sekcje raportów do przejrzenia: {{ count($staleMarks) }}" class="mb-4">
      Zmieniła się zatwierdzona wiedza, na której opierają się te sekcje. Ich treść nie została zmieniona — aktualizację zatwierdza się w edytorze raportu.
      <ul class="mt-2 list-disc pl-5">
        @foreach ($staleMarks as $mark)
          <li class="break-words">{{ $catalog['documents'][$mark['document_type']] ?? $mark['document_type'] }} · sekcja {{ $mark['target_id'] }} ← <a href="{{ $knowledgeBase }}/{{ $mark['item_uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $mark['item_title'] }}</a></li>
        @endforeach
      </ul>
    </x-bstorm.state>
  @endif

  <form method="get" class="mb-6 grid gap-3 bs-glass rounded-bs-card p-4 sm:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_repeat(3,minmax(0,12rem))_auto]" role="search" aria-label="Filtruj wiedzę">
    <x-bstorm.field id="k-q" name="q" label="Szukaj" type="search" :value="$filters['q']" />
    <x-bstorm.field id="k-category" name="kategoria" label="Kategoria" type="select" :options="['' => 'Wszystkie'] + $catalog['categories']" :selected="$filters['category']" />
    <x-bstorm.field id="k-type" name="typ" label="Typ" type="select" :options="['' => 'Wszystkie'] + $catalog['types']" :selected="$filters['type']" />
    <x-bstorm.field id="k-status" name="status" label="Status" type="select" :options="['' => 'Wszystkie'] + $catalog['statuses']" :selected="$filters['status']" />
    <div class="flex items-end gap-2">
      <x-bstorm.button type="submit" variant="secondary">Filtruj</x-bstorm.button>
      @if ($filtered)<x-bstorm.button variant="secondary" :href="$knowledgeBase">Wyczyść</x-bstorm.button>@endif
    </div>
  </form>

  @if ($items)
    <x-bstorm.pagination :paging="$paging" label="Stronicowanie wiedzy" class="mb-4" />
    <div class="flex flex-col gap-8">
      @foreach ($catalog['categories'] as $category => $categoryLabel)
        @continue(! $grouped->has($category))
        <section aria-labelledby="cat-{{ $category }}" class="min-w-0">
          <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h2 id="cat-{{ $category }}" class="text-lg font-semibold">{{ $categoryLabel }} ({{ $grouped[$category]->count() }})</h2>
          </div>
          <ul class="flex flex-col gap-3">
            @foreach ($grouped[$category] as $item)
              <li class="min-w-0 bs-glass rounded-bs-card p-4">
                <a href="{{ $knowledgeBase }}/{{ $item['uuid'] }}" class="break-words font-semibold text-bs-link underline-offset-2 hover:underline">{{ $item['title'] }}</a>
                <div class="mt-2">@include('brainstormer.knowledge.partials.meta', ['rev' => $item])</div>
                <p class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-bs-muted">
                  <span>rewizja {{ $item['revision_no'] }}</span>
                  @if ($item['approved_revision_no'] && (int) $item['approved_revision_no'] !== (int) $item['revision_no'])
                    <span>obowiązuje zatwierdzona rewizja {{ $item['approved_revision_no'] }}</span>
                  @elseif (! $item['approved_revision_no'])
                    <span>brak zatwierdzonej rewizji</span>
                  @endif
                  @if ($item['open_conflicts'] > 0)<span class="font-medium text-bs-warning">⚠ konflikt źródeł</span>@endif
                  @if ($item['pending_edits'] > 0)<span class="font-medium text-bs-info">◑ odłożony zapis</span>@endif
                </p>
              </li>
            @endforeach
          </ul>
        </section>
      @endforeach
    </div>
    @if ($paging['pages'] > 1)
      <x-bstorm.pagination :paging="$paging" label="Stronicowanie wiedzy (dół listy)" class="mt-6" />
    @endif
  @elseif ($filtered)
    <x-bstorm.state type="empty" title="Brak wpisów dla wybranych filtrów">Zmień filtry albo je wyczyść.</x-bstorm.state>
  @else
    <x-bstorm.state type="empty" title="Baza wiedzy jest pusta">
      Wiedzę można budować ręcznie — nie trzeba czekać na Discovery. Dodaj fakty ze źródłami (fragment materiału lub notatka), hipotezy do sprawdzenia, rekomendacje i braki wiedzy.
      @if ($canEdit)<div class="mt-3"><x-bstorm.button :href="$knowledgeBase . '/nowy'">Dodaj pierwszy wpis</x-bstorm.button></div>@endif
    </x-bstorm.state>
  @endif
@endsection
