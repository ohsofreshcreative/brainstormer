@extends('brainstormer.layouts.app')

@section('title', 'Materiały · ' . $project['name'])

{{-- Jedno miejsce na wejście do projektu: brief, notatki (np. z warsztatów koncepcyjnych) i pliki klienta --}}
@php
  $nonce = wp_create_nonce($nonceAction);
  $kindLabels = ['pdf' => 'PDF', 'text' => 'Tekst', 'markdown' => 'Markdown', 'image' => 'Obraz'];
  $aiFiles = count(array_filter($sources, fn ($s) => (int) $s['ai_allowed'] === 1));
  $brief = $old['brief'] ?? (string) $project['brief'];
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-6 text-bs-muted">
    Wszystko, co wiesz o kliencie, w jednym miejscu. AI korzysta z briefu, notatek i plików oznaczonych „Użyj w AI”
    (teraz: brief {{ trim($project['brief']) !== '' ? '✓' : '—' }} · notatki {{ count($notes) }} · pliki {{ $aiFiles }} z {{ count($sources) }}).
  </p>

  <div class="flex flex-col gap-6">
    {{-- Brief --}}
    <section id="brief" aria-labelledby="brief-heading" class="bs-glass min-w-0 rounded-bs-card p-5">
      <h2 id="brief-heading" class="mb-3 text-lg font-semibold">Brief</h2>
      @if ($canEdit)
        <form method="post" class="flex flex-col gap-3">
          <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
          <input type="hidden" name="do" value="brief">
          <input type="hidden" name="lock_version" value="{{ $project['lock_version'] }}">
          <x-bstorm.field id="project-brief" name="brief" label="Opis projektu" type="textarea" rows="8" maxlength="20000" :error="$formErrors['brief'] ?? null"
            hint="Czym zajmuje się firma, cel projektu, dla kogo jest strona, zakres i ograniczenia. Wklej też ustalenia z rozmów.">{{ $brief }}</x-bstorm.field>
          <div><x-bstorm.button type="submit">Zapisz brief</x-bstorm.button></div>
        </form>
      @elseif (trim($project['brief']) !== '')
        <p class="whitespace-pre-line break-words">{{ $project['brief'] }}</p>
      @else
        <p class="text-bs-muted">Brief nie został jeszcze uzupełniony.</p>
      @endif
    </section>

    {{-- Notatki --}}
    <section id="notatki" aria-labelledby="notes-heading" class="bs-glass min-w-0 rounded-bs-card p-5">
      <h2 id="notes-heading" class="mb-3 text-lg font-semibold">Notatki <span class="text-sm font-normal text-bs-muted">{{ count($notes) }}</span></h2>

      @if ($notes)
        <ul class="mb-4 flex flex-col divide-y divide-bs-border">
          @foreach ($notes as $note)
            <li class="py-3">
              <div class="flex flex-wrap items-baseline justify-between gap-2">
                @if ($canEdit)
                  <a href="{{ $projectBase }}/notatki/{{ $note['uuid'] }}" class="break-words font-semibold text-bs-link hover:underline">{{ $note['title'] }}</a>
                @else
                  <span class="break-words font-semibold">{{ $note['title'] }}</span>
                @endif
                <span class="text-sm text-bs-muted">{{ $note['author'] }} · {{ get_date_from_gmt($note['updated_at'], 'Y-m-d') }}</span>
              </div>
              <p class="mt-1 line-clamp-3 whitespace-pre-line break-words text-bs-muted">{{ $note['body'] }}</p>
            </li>
          @endforeach
        </ul>
      @endif

      @if ($canEdit)
        <details @if (! $notes || ! empty($formErrors['note'])) open @endif>
          <summary class="inline-flex min-h-11 cursor-pointer items-center gap-2 font-medium text-bs-link"><x-bstorm.icon name="plus" />Dodaj notatkę</summary>
          <form method="post" class="mt-3 flex flex-col gap-3">
            <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
            <input type="hidden" name="do" value="note">
            <x-bstorm.field id="note-title" name="title" label="Tytuł" maxlength="190" required :value="$old['title'] ?? ''" placeholder="np. Warsztat koncepcyjny 12.11" />
            <x-bstorm.field id="note-body" name="body" label="Treść" type="textarea" rows="6" :error="$formErrors['note'] ?? null">{{ $old['body'] ?? '' }}</x-bstorm.field>
            <div><x-bstorm.button type="submit">Dodaj notatkę</x-bstorm.button></div>
          </form>
        </details>
      @elseif (! $notes)
        <p class="text-bs-muted">Brak notatek.</p>
      @endif
    </section>

    {{-- Strona klienta --}}
    <section id="strona" aria-labelledby="site-heading" class="bs-glass min-w-0 rounded-bs-card p-5">
      <h2 id="site-heading" class="mb-1 text-lg font-semibold">Obecna strona klienta</h2>
      <p class="mb-3 text-bs-muted">Wklej adres — aplikacja odczyta stronę główną i podstrony z menu, a AI uwzględni je przy pytaniach.</p>
      @if ($canEdit)
        <form method="post" class="flex flex-wrap items-end gap-3">
          <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
          <input type="hidden" name="do" value="website">
          <div class="min-w-0 flex-1">
            <x-bstorm.field id="site-url" name="site_url" label="Adres strony" type="url" inputmode="url" placeholder="https://firma.pl"
              :value="$old['site_url'] ?? $siteUrl" :error="$formErrors['site_url'] ?? null" />
          </div>
          <x-bstorm.button type="submit" data-bs-busy="Odczytuję stronę…">{{ $siteUrl ? 'Odczytaj ponownie' : 'Odczytaj stronę' }}</x-bstorm.button>
        </form>
      @elseif ($siteUrl)
        <p class="break-all">{{ $siteUrl }}</p>
      @endif
    </section>

    {{-- Pliki --}}
    <section id="pliki" aria-labelledby="files-heading" class="bs-glass min-w-0 rounded-bs-card p-5">
      <h2 id="files-heading" class="mb-3 text-lg font-semibold">Pliki klienta <span class="text-sm font-normal text-bs-muted">{{ count($sources) }}</span></h2>

      @if ($sources)
        <ul class="mb-4 flex flex-col divide-y divide-bs-border">
          @foreach ($sources as $source)
            <li class="flex flex-wrap items-center justify-between gap-3 py-3">
              <div class="min-w-0">
                <a href="{{ $projectBase }}/materialy/{{ $source['uuid'] }}" class="break-words font-semibold text-bs-link hover:underline">{{ $source['title'] }}</a>
                <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-bs-muted">
                  <span>{{ $kindLabels[$source['kind']] ?? $source['kind'] }}</span>
                  <span>{{ \App\Brainstormer\Sources\Limits::human((int) $source['size_bytes']) }}</span>
                  @include('brainstormer.projects.partials.parse-status', ['status' => $source['parse_status']])
                </p>
              </div>
              @if ($canEdit)
                <form method="post">
                  <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
                  <input type="hidden" name="source" value="{{ $source['uuid'] }}">
                  <input type="hidden" name="do" value="{{ $source['ai_allowed'] ? 'ai_deny' : 'ai_allow' }}">
                  <button type="submit" aria-pressed="{{ $source['ai_allowed'] ? 'true' : 'false' }}"
                    class="inline-flex min-h-11 items-center gap-2 rounded-bs-control border border-bs-border-strong px-3 text-sm font-medium hover:border-bs-accent aria-pressed:border-bs-accent aria-pressed:bg-bs-accent-soft aria-pressed:text-bs-link">
                    @if ($source['ai_allowed'])<x-bstorm.icon name="check" size="16" />@endif Użyj w AI
                  </button>
                </form>
              @elseif ($source['ai_allowed'])
                <span class="text-sm text-bs-link">Używany w AI</span>
              @endif
            </li>
          @endforeach
        </ul>
      @endif

      @if ($canEdit)
        <form method="post" enctype="multipart/form-data" class="flex flex-col gap-3">
          <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
          <input type="hidden" name="do" value="upload">
          <div class="grid gap-4 sm:grid-cols-2">
            <x-bstorm.field id="source-file" name="file" label="Plik" type="file" required accept=".pdf,.txt,.md,.png,.jpg,.jpeg,.webp"
              :error="$formErrors['file'] ?? null" :hint="'PDF, TXT, MD, PNG, JPEG, WebP · do ' . $limits['file']" />
            <x-bstorm.field id="source-title" name="title" label="Nazwa (opcjonalnie)" maxlength="190" hint="Domyślnie nazwa pliku." />
          </div>
          <label class="flex min-h-11 items-center gap-2"><input type="checkbox" name="ai_allowed" value="1" checked class="size-5"> Użyj w AI</label>
          <div><x-bstorm.button type="submit"><x-bstorm.icon name="plus" />Dodaj plik</x-bstorm.button></div>
        </form>
        <p class="mt-3 text-sm text-bs-muted">Pliki są prywatne i dostępne tylko dla członków projektu. Tekst ze skanów i obrazów nie jest odczytywany — wpisz go w notatce.</p>
      @elseif (! $sources)
        <p class="text-bs-muted">Brak plików.</p>
      @endif
    </section>
  </div>
@endsection
