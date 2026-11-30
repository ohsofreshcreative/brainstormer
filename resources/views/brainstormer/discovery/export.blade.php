@extends('brainstormer.layouts.app')

@section('title', 'Eksport v' . $export['version_no'] . ' · ' . $session['title'])

@php
  $sessionBase = $projectBase . '/discovery/' . $session['uuid'];
  $data = $export['payload_data'];
  $categories = \App\Brainstormer\Knowledge\Catalog::CATEGORIES;
  $dc = \App\Brainstormer\Discovery\Catalog::class;
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.discovery.partials.session-nav', ['sessionTab' => 'eksport'])

  <p class="mb-4"><a href="{{ $sessionBase }}/eksport" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Wszystkie eksporty</a></p>

  @if (! $export['intact'])
    <x-bstorm.state type="error" title="Suma kontrolna niezgodna" class="mb-6" live>Treść snapshotu nie zgadza się z zapisaną sumą SHA-256 — nie używaj tego pliku.</x-bstorm.state>
  @endif

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <div class="flex min-w-0 flex-col gap-6">
      <x-bstorm.card title="Podgląd eksportu v{{ $export['version_no'] }}">
        <p class="mb-4 text-sm text-bs-muted">Zestaw v{{ $export['set_version'] }} · {{ $export['question_count'] }} pytań · {{ ! empty($data['scope']['include_answers']) ? 'z odpowiedziami' : 'bez odpowiedzi' }} · {{ ! empty($data['scope']['include_help']) ? 'z notatkami' : 'bez notatek' }}</p>
        <div class="flex flex-col gap-6">
          @foreach ($data['sections'] ?? [] as $section)
            <section>
              <h3 class="break-words font-semibold">{{ $section['title'] }}</h3>
              <p class="break-all font-mono text-xs text-bs-muted">{{ $section['uuid'] ?? '—' }}</p>
              <ol class="mt-2 flex flex-col gap-3">
                @foreach ($section['questions'] as $q)
                  <li class="min-w-0 rounded-lg border border-bs-border p-3">
                    <p class="break-words"><span class="text-bs-muted">{{ $q['position'] }}.</span> {{ $q['text'] }}</p>
                    <p class="mt-1 text-sm text-bs-muted">{{ $categories[$q['category']] ?? $q['category'] }} · v{{ $q['version'] }} · <span class="break-all font-mono">{{ $q['uuid'] }}</span></p>
                    @if (isset($q['help']) && $q['help'] !== '')<p class="mt-1 break-words text-sm text-bs-muted">Notatka: {{ $q['help'] }}</p>@endif
                    @isset($q['answer'])
                      <p class="mt-2 break-words text-sm"><x-bstorm.status :status="$q['answer']['state']" />@if (! empty($q['answer']['text'])) {{ $q['answer']['text'] }}@endif</p>
                    @endisset
                  </li>
                @endforeach
              </ol>
            </section>
          @endforeach
        </div>
      </x-bstorm.card>

      <x-bstorm.card title="Plik JSON">
        <pre class="max-h-96 overflow-auto whitespace-pre-wrap break-all rounded-lg bg-bs-workspace p-3 font-mono text-xs">{{ $export['payload'] }}</pre>
      </x-bstorm.card>
    </div>

    <x-bstorm.card title="Wersja i integralność">
      <dl class="grid gap-x-3 gap-y-1 text-sm sm:grid-cols-[auto_minmax(0,1fr)] sm:gap-y-2">
        <dt class="text-bs-muted">Format</dt><dd class="break-all">{{ $data['format'] ?? '—' }}</dd>
        <dt class="text-bs-muted">Eksport</dt><dd class="break-all font-mono">{{ $export['uuid'] }}</dd>
        <dt class="text-bs-muted">Wersja</dt><dd>{{ $export['version_no'] }}</dd>
        <dt class="text-bs-muted">Sesja</dt><dd class="break-all font-mono">{{ $data['session']['uuid'] ?? '' }}</dd>
        <dt class="text-bs-muted">SHA-256</dt><dd class="break-all font-mono">{{ $export['sha256'] }}</dd>
        <dt class="text-bs-muted">Integralność</dt><dd>{{ $export['intact'] ? 'zgodna' : 'NIEZGODNA' }}</dd>
        <dt class="text-bs-muted">Utworzono</dt><dd class="break-words">{{ get_date_from_gmt($export['created_at'], 'Y-m-d H:i') }}, {{ $export['author'] }}</dd>
      </dl>
      <div class="mt-4"><x-bstorm.button :href="$sessionBase . '/eksport/' . $export['uuid'] . '/pobierz'">Pobierz JSON</x-bstorm.button></div>
      <p class="mt-3 text-sm text-bs-muted">Plik jest dostępny tylko dla członków projektu. Brak automatycznej wysyłki.</p>
    </x-bstorm.card>
  </div>
@endsection
