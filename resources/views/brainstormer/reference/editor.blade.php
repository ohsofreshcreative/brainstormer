@extends('brainstormer.layouts.app')

@section('title', 'Szkielet edytora')

@section('content')
  <x-bstorm.page-header title="UX Strategy — projekt demonstracyjny" eyebrow="Widoki wzorcowe · szkielet edytora plansz">
    <x-slot:meta>
      <x-bstorm.status status="demo" label="Szkielet — bez zapisu" />
      <span class="text-sm text-bs-muted">Raport: UX · Wersja: demo · Zapis: niedostępny (etap 11)</span>
    </x-slot:meta>
    <x-slot:actions>
      <x-bstorm.button variant="secondary" unavailable="Cofnij / ponów — etap 11.">Cofnij</x-bstorm.button>
      <x-bstorm.button unavailable="Eksport PDF — etap 12.">Eksportuj PDF</x-bstorm.button>
    </x-slot:actions>
  </x-bstorm.page-header>
  <x-bstorm.demo-notice />

  <div class="mb-4 flex flex-wrap gap-3 xl:hidden">
    <x-bstorm.button variant="secondary" data-bs-drawer-open aria-controls="editor-thumbs" aria-expanded="false">Plansze</x-bstorm.button>
    <x-bstorm.button variant="secondary" data-bs-drawer-open aria-controls="editor-inspector" aria-expanded="false">Inspektor</x-bstorm.button>
  </div>

  <div class="grid gap-6 xl:grid-cols-[minmax(0,14rem)_minmax(0,1fr)_minmax(0,20rem)]">
    <x-bstorm.drawer id="editor-thumbs" title="Plansze" side="left" breakpoint="xl" class="rounded-xl border border-bs-border">
      <h2 class="mb-3 hidden text-lg font-semibold xl:block">Plansze</h2>
      <ol class="flex flex-col gap-2">
        @foreach (\App\Brainstormer\Support\DemoData::slides() as $slide)
          <li><x-bstorm.thumbnail :number="$slide['n']" :title="$slide['title']" :type="$slide['type']" :current="$loop->index === 2" /></li>
        @endforeach
      </ol>
      <div class="mt-4 flex flex-col gap-2">
        <x-bstorm.button variant="secondary" size="sm" unavailable="Przenoszenie góra/dół — etap 11.">Przenieś w górę</x-bstorm.button>
        <x-bstorm.button variant="secondary" size="sm" unavailable="Dodawanie stron — etap 11.">Dodaj planszę</x-bstorm.button>
      </div>
    </x-bstorm.drawer>

    <section aria-label="Plansza 3" class="min-w-0">
      <div id="plansza-3" class="aspect-video w-full overflow-hidden bs-glass rounded-bs-card p-[4%] shadow-sm">
        <p class="text-xs font-medium uppercase tracking-wide text-bs-link">Odbiorcy i persony</p>
        <h2 class="mt-2 break-words text-xl font-bold md:text-3xl">Persona: kierowniczka zakupów</h2>
        <div class="mt-4 grid grid-cols-2 gap-4 text-sm md:text-base">
          <div class="rounded-lg bg-bs-workspace p-3">Cele: szybkie porównanie ofert (demo).</div>
          <div class="rounded-lg bg-bs-workspace p-3">Bariery: brak cen w serwisie (demo).</div>
        </div>
      </div>
      <p class="mt-2 text-sm text-bs-muted">Plansza 3 z 5 · format 16:9 · kontrola przepełnienia — etap 11</p>
    </section>

    <x-bstorm.drawer id="editor-inspector" title="Inspektor" breakpoint="xl" class="rounded-xl border border-bs-border">
      <h2 class="mb-3 hidden text-lg font-semibold xl:block">Inspektor</h2>
      @include('brainstormer.partials.inspector', ['inspectorId' => 'editor-inspector-tabs'])
    </x-bstorm.drawer>
  </div>
@endsection
