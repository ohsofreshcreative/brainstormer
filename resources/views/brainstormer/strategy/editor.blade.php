@extends('brainstormer.layouts.app')

@section('title', 'Edytor · ' . $doc['title'])

@php
  $docBase = $strategyBase . '/' . $doc['uuid'];
  $aiReady = in_array($ai['state'], ['fixture', 'live'], true);
  $btn = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-bs-border-strong bg-bs-surface px-3 text-sm font-medium hover:bg-bs-workspace disabled:cursor-not-allowed disabled:opacity-50';
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4 text-sm"><a href="{{ $docBase }}" class="text-bs-link underline underline-offset-2">← {{ $doc['title'] }}</a></p>

  <div id="bs-editor" class="bs-editor" data-bs-editor
    data-base="{{ $docBase }}"
    data-nonce="{{ $canEdit ? wp_create_nonce($nonceAction) : '' }}"
    data-ai="{{ $aiReady ? $ai['state'] : 'unconfigured' }}"
    data-state="loading">

    {{-- Nagłówek: nazwa, typ raportu, status zapisu, wersja --}}
    <header class="mb-4 bs-glass rounded-bs-card p-4">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
          <p class="text-sm font-medium text-bs-muted">{{ $typeLabel }} · edytor plansz</p>
          <h2 class="break-words text-xl font-bold" data-bs-ed-title>{{ $doc['title'] }}</h2>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-sm">
          <span role="status" aria-live="polite" data-bs-ed-status class="inline-flex min-h-9 items-center gap-2 rounded-full border border-bs-border px-3">Ładowanie edytora…</span>
          <span data-bs-ed-revision class="text-bs-muted">r{{ $doc['revision_no'] }}</span>
        </div>
      </div>
      <div class="mt-3 flex flex-wrap items-center gap-2" role="toolbar" aria-label="Narzędzia edytora">
        @if ($canEdit)
          <button type="button" class="{{ $btn }}" data-bs-ed-undo disabled aria-keyshortcuts="Control+Z">Cofnij</button>
          <button type="button" class="{{ $btn }}" data-bs-ed-redo disabled aria-keyshortcuts="Control+Shift+Z">Ponów</button>
          <button type="button" class="{{ $btn }}" data-bs-ed-save>Zapisz teraz</button>
        @endif
        <button type="button" class="{{ $btn }}" data-bs-ed-preview aria-pressed="false">Podgląd</button>
        <label class="inline-flex min-h-11 items-center gap-2 text-sm">Powiększenie
          <select data-bs-ed-zoom class="min-h-11 rounded-lg border border-bs-border-strong bg-bs-surface px-2">
            <option value="100">100%</option>
            <option value="75">75%</option>
            <option value="50">50%</option>
          </select>
        </label>
        <a href="{{ $docBase }}/historia" class="{{ $btn }}">Historia i przywracanie</a>
        <a href="{{ $docBase }}/eksport" class="{{ $btn }}" data-bs-ed-export>Eksport PDF</a>
        <button type="button" class="{{ $btn }} xl:hidden" data-bs-ed-toggle="bs-ed-left" aria-controls="bs-ed-left" aria-expanded="false">Plansze</button>
        <button type="button" class="{{ $btn }} xl:hidden" data-bs-ed-toggle="bs-ed-right" aria-controls="bs-ed-right" aria-expanded="false">Inspektor</button>
      </div>
    </header>

    @unless ($canEdit)
      <x-bstorm.state type="forbidden" title="Tylko odczyt" class="mb-4">
        Masz dostęp do odczytu tego {{ $typeGen }}. Możesz przeglądać plansze i podgląd; zmiany, AI i przywracanie są niedostępne.
      </x-bstorm.state>
    @endunless

    <noscript>
      <x-bstorm.state type="error" title="Edytor wymaga JavaScriptu" class="mb-4">Bez JavaScriptu możesz poprawiać sekcje formularzem na stronie dokumentu.</x-bstorm.state>
    </noscript>

    <div data-bs-ed-notices class="mb-4 flex flex-col gap-3" aria-live="polite"></div>

    <div class="bs-ed-grid grid gap-4 xl:grid-cols-[12rem_minmax(0,1fr)_17rem]" data-bs-ed-layout>
      <aside id="bs-ed-left" class="bs-ed-panel min-w-0 max-xl:hidden max-xl:data-[open=true]:block xl:sticky xl:top-4 xl:max-h-[calc(100vh-2rem)] xl:self-start xl:overflow-y-auto xl:pr-1" data-open="false" aria-label="Sekcje i plansze">
        <div data-bs-ed-thumbs></div>
      </aside>

      <section class="min-w-0 xl:sticky xl:top-4 xl:self-start" aria-label="Plansza">
        <div data-bs-ed-canvas class="min-w-0"></div>
      </section>

      <aside id="bs-ed-right" class="bs-ed-panel min-w-0 max-xl:hidden max-xl:data-[open=true]:block xl:sticky xl:top-4 xl:max-h-[calc(100vh-2rem)] xl:self-start xl:overflow-y-auto" data-open="false" aria-label="Inspektor">
        <div data-bs-ed-inspector class="bs-glass rounded-bs-card p-3"></div>
      </aside>
    </div>

    {{-- Pomiar przepełnienia plansz (poza ekranem, ta sama szerokość logiczna co plansza) --}}
    <div data-bs-ed-measure aria-hidden="true" class="bs-ed-measure"></div>

    <div data-bs-ed-dialog></div>

    <script type="application/json" id="bs-editor-data">{!! wp_json_encode($editor + ['actions' => $actions], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
  </div>
@endsection
