@extends('brainstormer.layouts.app')

@section('title', 'Układ Discovery')

@section('content')
  <x-bstorm.page-header title="Discovery — warsztat" eyebrow="Widoki wzorcowe · układ pracy Discovery">
    <x-slot:meta><x-bstorm.status status="demo" /><span class="text-sm text-bs-muted">Moduł: etap 06 · FigJam: etap 07</span></x-slot:meta>
    <x-slot:actions>
      <x-bstorm.button unavailable="Eksport do FigJam — etap 07, po konfiguracji test boardu.">Eksportuj do FigJam</x-bstorm.button>
    </x-slot:actions>
  </x-bstorm.page-header>
  <x-bstorm.demo-notice />

  <div class="grid gap-6 xl:grid-cols-[minmax(0,20rem)_minmax(0,1fr)_minmax(0,18rem)]">
    <x-bstorm.card title="Pytania">
      <ol class="flex flex-col gap-2">
        @foreach (\App\Brainstormer\Support\DemoData::discoveryQuestions() as $question)
          <li class="rounded-lg border border-bs-border p-3 {{ $loop->first ? 'border-bs-accent bg-bs-accent-soft' : '' }}">
            <p class="text-xs font-medium text-bs-muted">{{ $question['id'] }} · {{ $question['category'] }}</p>
            <p class="mt-1 break-words">{{ $question['text'] }}</p>
            <div class="mt-2 flex flex-wrap items-center gap-2">
              <x-bstorm.status :status="$question['status']" />
              <span class="text-sm text-bs-muted">Odpowiedzi: {{ $question['answers'] }}</span>
            </div>
          </li>
        @endforeach
      </ol>
    </x-bstorm.card>

    <x-bstorm.card title="Q1 · Jaki wynik biznesowy ma przynieść projekt w ciągu 12 miesięcy?">
      <ul class="grid gap-3 md:grid-cols-2">
        @foreach (['Wzrost liczby zapytań B2B — założenie do weryfikacji', 'Skrócenie czasu przygotowania oferty', 'Wejście na nowy rynek regionalny'] as $answer)
          <li class="rounded-lg bg-bs-warning-soft p-4 break-words">{{ $answer }}</li>
        @endforeach
      </ul>
      <div class="mt-4">
        <x-bstorm.button variant="secondary" unavailable="Dodawanie odpowiedzi — etap 06.">Dodaj odpowiedź</x-bstorm.button>
      </div>
    </x-bstorm.card>

    <x-bstorm.card title="Podsumowanie sesji">
      <dl class="grid grid-cols-2 gap-3 text-sm">
        <dt class="text-bs-muted">Pytania</dt><dd>4</dd>
        <dt class="text-bs-muted">Z odpowiedziami</dt><dd>3</dd>
        <dt class="text-bs-muted">Źródło</dt><dd>Aplikacja (demo)</dd>
      </dl>
      <x-bstorm.state type="unconfigured" title="FigJam" class="mt-4">Test board nie jest skonfigurowany.</x-bstorm.state>
    </x-bstorm.card>
  </div>
@endsection
