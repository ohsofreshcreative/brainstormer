@extends('brainstormer.layouts.app')

@section('title', 'Komponenty')

@section('content')
  <x-bstorm.page-header title="Komponenty" eyebrow="Widoki wzorcowe" />
  <x-bstorm.demo-notice />

  <div class="grid gap-6 xl:grid-cols-2">
    <x-bstorm.card title="Przyciski">
      <div class="flex flex-wrap items-start gap-3">
        <x-bstorm.button>Główna akcja</x-bstorm.button>
        <x-bstorm.button variant="secondary">Drugorzędna</x-bstorm.button>
        <x-bstorm.button variant="ghost">Pomocnicza</x-bstorm.button>
        <x-bstorm.button variant="danger">Usuń</x-bstorm.button>
        <x-bstorm.button unavailable="Generowanie AI pojawi się w etapie 05.">Generuj propozycję</x-bstorm.button>
      </div>
    </x-bstorm.card>

    <x-bstorm.card title="Statusy">
      <div class="flex flex-wrap gap-2">
        @foreach (['done', 'running', 'pending', 'planned', 'partial', 'stale', 'blocked', 'failed', 'interrupted', 'invalid', 'demo'] as $status)
          <x-bstorm.status :status="$status" />
        @endforeach
      </div>
    </x-bstorm.card>

    <x-bstorm.card title="Formularz">
      <form class="flex flex-col gap-4" onsubmit="return false">
        <x-bstorm.field id="demo-name" label="Nazwa projektu" value="Przykład sp. z o.o." hint="Maksymalnie 190 znaków." />
        <x-bstorm.field id="demo-goal" label="Cel biznesowy" error="Pole wymagane — opisz cel w jednym zdaniu." />
        <x-bstorm.field id="demo-type" label="Typ raportu" type="select" :options="['ux' => 'UX Strategy', 'marketing' => 'Marketing Strategy']" />
        <x-bstorm.field id="demo-notes" label="Notatka" type="textarea">Notatka demonstracyjna.</x-bstorm.field>
        <label class="inline-flex min-h-11 items-center gap-2"><input type="checkbox" class="size-5 accent-bs-accent"> Uwzględnij materiały z warsztatu</label>
        <div><x-bstorm.button unavailable="Zapis danych — od etapu 03.">Zapisz</x-bstorm.button></div>
      </form>
    </x-bstorm.card>

    <x-bstorm.card title="Zakładki i drawer">
      <x-bstorm.tabs id="demo-tabs" label="Przykładowe zakładki" :tabs="['a' => 'Podsumowanie', 'b' => 'Źródła', 'c' => 'Historia']">
        <x-slot:a><p>Panel „Podsumowanie”. Strzałki ← → przełączają zakładki, Home/End — pierwsza i ostatnia.</p></x-slot:a>
        <x-slot:b><p>Panel „Źródła” — dane demonstracyjne.</p></x-slot:b>
        <x-slot:c><p>Panel „Historia” — wersje pojawią się w etapie 04.</p></x-slot:c>
      </x-bstorm.tabs>

      <div class="mt-6">
        <x-bstorm.button variant="secondary" data-bs-drawer-open aria-controls="demo-drawer" aria-expanded="false">Otwórz drawer</x-bstorm.button>
      </div>
    </x-bstorm.card>

    <x-bstorm.card title="Miniatury plansz">
      <ol class="grid grid-cols-2 gap-3">
        @foreach (\App\Brainstormer\Support\DemoData::slides() as $slide)
          <li><x-bstorm.thumbnail :number="$slide['n']" :title="$slide['title']" :type="$slide['type']" :current="$loop->index === 2" /></li>
        @endforeach
      </ol>
    </x-bstorm.card>

    <x-bstorm.card title="Inspektor">
      @include('brainstormer.partials.inspector', ['inspectorId' => 'demo-inspector'])
    </x-bstorm.card>
  </div>

  <x-bstorm.drawer id="demo-drawer" title="Przykładowy drawer">
    <p class="mb-4">Fokus pozostaje w panelu; Esc lub „Zamknij” wraca do przycisku otwierającego.</p>
    <x-bstorm.field id="drawer-field" label="Pole w drawerze" />
  </x-bstorm.drawer>
@endsection
