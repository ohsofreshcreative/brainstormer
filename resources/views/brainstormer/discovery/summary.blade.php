@extends('brainstormer.layouts.app')

@section('title', 'Podsumowanie warsztatu · ' . $project['name'])

{{-- Podsumowanie warsztatu dla klienta: notatki → AI → strony A4 (edycja + podgląd z tłem) → PDF --}}
@php
  $nonce = wp_create_nonce($nonceAction);
  $doc = $summary['doc'];
  $aiReady = in_array($ai['state'], ['live', 'fixture'], true);
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-6"><a href="{{ $projectBase }}/discovery" class="font-medium text-bs-link hover:underline">← Wróć do pytań Discovery</a></p>

  @if ($running)
    <div data-bs-autorefresh="5" aria-live="polite" class="bs-glass mb-6 flex items-center gap-3 rounded-bs-card p-4">
      <x-bstorm.icon name="sparkles" class="animate-pulse text-bs-link" />
      <span>AI układa podsumowanie w strony A4. Strona odświeży się sama.</span>
    </div>
  @elseif ($failed)
    <x-bstorm.state type="error" title="Nie udało się przygotować podsumowania" class="mb-6">{{ $failed['error_message'] ?: 'Spróbuj ponownie.' }}</x-bstorm.state>
  @endif

  <div class="flex flex-col gap-6">
    {{-- Notatki --}}
    <section aria-labelledby="notes-heading" class="bs-glass min-w-0 rounded-bs-card p-5">
      <h2 id="notes-heading" class="mb-1 text-lg font-semibold">1. Notatki z warsztatu</h2>
      <p class="mb-3 text-bs-muted">Wklej notatki (podpowiadamy odpowiedzi klienta wpisane w Discovery). AI ułoży z nich podsumowanie na strony A4.</p>
      @if ($canEdit)
        <form method="post" class="flex flex-col gap-3" @if ($doc) onsubmit="return confirm('Wygenerować od nowa? Obecna treść stron zostanie zastąpiona.')" @endif>
          <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
          <input type="hidden" name="do" value="generate">
          <input type="hidden" name="request_token" value="{{ $requestToken }}">
          <x-bstorm.field id="summary-notes" name="notes" label="Notatki" type="textarea" rows="12" maxlength="60000" :error="$formErrors['notes'] ?? ($formErrors['form'] ?? null)">{{ $notes }}</x-bstorm.field>
          <div class="flex flex-wrap items-center gap-3">
            @if ($aiReady)
              <x-bstorm.button type="submit" :disabled="$running">
                <x-bstorm.icon name="sparkles" />{{ $doc ? 'Wygeneruj ponownie' : 'Wygeneruj podsumowanie' }}
              </x-bstorm.button>
            @else
              <x-bstorm.button :unavailable="'Połącz AI w Ustawieniach → Integracja AI.'"><x-bstorm.icon name="sparkles" />Wygeneruj podsumowanie</x-bstorm.button>
            @endif
          </div>
        </form>
      @endif
    </section>

    @if ($doc)
      {{-- Tło --}}
      <section aria-labelledby="bg-heading" class="bs-glass min-w-0 rounded-bs-card p-5">
        <h2 id="bg-heading" class="mb-3 text-lg font-semibold">2. Tło stron</h2>
        @if ($canEdit)
          <div class="grid gap-6 md:grid-cols-2">
            @foreach (['cover' => 'Tło pierwszej strony (okładka)', 'background' => 'Tło pozostałych stron'] as $slot => $label)
              <div class="flex flex-col gap-3">
                <form method="post" class="flex flex-col gap-2">
                  <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
                  <input type="hidden" name="do" value="save">
                  <input type="hidden" name="title" value="{{ $doc['title'] }}">
                  <input type="hidden" name="subtitle" value="{{ $doc['subtitle'] }}">
                  @foreach ($doc['pages'] as $p => $page)
                    @foreach ($page['sections'] as $s => $section)
                      <input type="hidden" name="pages[{{ $p }}][sections][{{ $s }}][heading]" value="{{ $section['heading'] }}">
                      <input type="hidden" name="pages[{{ $p }}][sections][{{ $s }}][body]" value="{{ $section['body'] }}">
                    @endforeach
                  @endforeach
                  <label for="bg-{{ $slot }}" class="font-medium">{{ $label }}</label>
                  <div class="flex flex-wrap gap-2">
                    <select id="bg-{{ $slot }}" name="{{ $slot }}" class="min-h-11 min-w-0 flex-1 rounded-lg border border-bs-border-strong bg-bs-surface px-3">
                      <option value="">{{ $slot === 'cover' ? 'Jak pozostałe strony' : 'Bez tła (białe)' }}</option>
                      @foreach ($backgrounds as $bg)
                        <option value="{{ $bg['uuid'] }}" @selected($summary[$slot] === $bg['uuid'])>{{ $bg['label'] ?: 'Obraz' }} · {{ $bg['width'] }}×{{ $bg['height'] }}</option>
                      @endforeach
                    </select>
                    <x-bstorm.button type="submit" variant="secondary">Ustaw</x-bstorm.button>
                  </div>
                  @php($colors = \App\Brainstormer\Discovery\SummaryService::colors($summary, $slot))
                  <div class="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm">
                    <label class="flex min-h-11 items-center gap-2"><input type="color" name="colors[{{ $slot }}][text]" value="{{ $colors['text'] ?: '#1b1f24' }}" class="h-9 w-12 cursor-pointer rounded border border-bs-border-strong bg-transparent"> Kolor tekstu</label>
                    <label class="flex min-h-11 items-center gap-2"><input type="color" name="colors[{{ $slot }}][heading]" value="{{ $colors['heading'] ?: ($colors['text'] ?: '#1b1f24') }}" class="h-9 w-12 cursor-pointer rounded border border-bs-border-strong bg-transparent"> Kolor nagłówków</label>
                    <label class="flex min-h-11 items-center gap-2"><input type="checkbox" name="colors[{{ $slot }}][heading_same]" value="1" class="size-5" @checked($colors['heading'] === '')> Nagłówki jak tekst</label>
                  </div>
                  @if ($slot === 'cover')
                    <p class="text-xs text-bs-muted">Gdy okładka nie ma własnego tła, używa tła i kolorów pozostałych stron.</p>
                  @endif
                </form>
                <form method="post" enctype="multipart/form-data" class="flex flex-wrap items-end gap-2">
                  <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
                  <input type="hidden" name="do" value="upload">
                  <input type="hidden" name="slot" value="{{ $slot }}">
                  <x-bstorm.field id="up-{{ $slot }}" name="file" label="Albo wgraj nowy obraz" type="file" accept=".png,.jpg,.jpeg,.webp" required
                    :error="($formErrors['file'] ?? null)" hint="PNG/JPEG/WebP, najlepiej pionowy A4 (2480×3508 px)." />
                  <x-bstorm.button type="submit" variant="secondary">Wgraj</x-bstorm.button>
                </form>
              </div>
            @endforeach
          </div>
        @endif
      </section>

      {{-- Strony --}}
      <section id="strony" aria-labelledby="pages-heading" class="min-w-0">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
          <h2 id="pages-heading" class="text-lg font-semibold">3. Strony A4 <span class="text-sm font-normal text-bs-muted">{{ count($doc['pages']) }}</span></h2>
          <x-bstorm.button :href="$pdfUrl" target="_blank" rel="noopener" data-bs-summary-pdf="{{ $pdfName }}"><x-bstorm.icon name="download" /><span data-bs-summary-pdf-label>Pobierz PDF dla klienta</span></x-bstorm.button>
        </div>

        <style>{!! $css !!}</style>

        <form method="post" class="flex flex-col gap-8">
          <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
          <input type="hidden" name="do" value="save">

          @if ($canEdit)
            <div class="bs-glass grid gap-3 rounded-bs-card p-5 md:grid-cols-2">
              <x-bstorm.field id="sum-title" name="title" label="Tytuł dokumentu" maxlength="120" :value="$doc['title']" />
              <x-bstorm.field id="sum-sub" name="subtitle" label="Podtytuł" maxlength="200" :value="$doc['subtitle']" />
            </div>
          @endif

          @foreach ($doc['pages'] as $p => $page)
            <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_auto]">
              @if ($canEdit)
                <fieldset class="bs-glass flex min-w-0 flex-col gap-4 rounded-bs-card p-5">
                  <legend class="sr-only">Strona {{ $p + 1 }}</legend>
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="font-semibold">Strona {{ $p + 1 }}</h3>
                    <label class="flex min-h-11 items-center gap-2 text-sm text-bs-danger"><input type="checkbox" name="pages[{{ $p }}][delete]" value="1" class="size-5"> Usuń stronę</label>
                  </div>
                  @foreach ($page['sections'] as $s => $section)
                    <div class="flex flex-col gap-2 border-t border-bs-border pt-3">
                      <x-bstorm.field id="h-{{ $p }}-{{ $s }}" name="pages[{{ $p }}][sections][{{ $s }}][heading]" label="Nagłówek" maxlength="120" :value="$section['heading']" />
                      <x-bstorm.field id="b-{{ $p }}-{{ $s }}" name="pages[{{ $p }}][sections][{{ $s }}][body]" label="Treść" type="textarea" rows="6" maxlength="2400"
                        hint="Akapity oddziel pustą linią, punkty zaczynaj od „- ”.">{{ $section['body'] }}</x-bstorm.field>
                      <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="pages[{{ $p }}][sections][{{ $s }}][delete]" value="1" class="size-5"> Usuń sekcję</label>
                    </div>
                  @endforeach
                  @if (count($page['sections']) < \App\Brainstormer\Discovery\SummaryService::SECTIONS_MAX)
                    <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="pages[{{ $p }}][add_section]" value="1" class="size-5"> Dodaj sekcję na tej stronie (po zapisie)</label>
                  @endif
                </fieldset>
              @endif

              {{-- Podgląd strony A4 w skali ~0,5 --}}
              <div class="overflow-hidden rounded-bs-control shadow-lg" style="width: calc(210mm * .5); height: calc(297mm * .5)" aria-label="Podgląd strony {{ $p + 1 }}">
                <div style="transform: scale(.5); transform-origin: 0 0">
                  {!! \App\Brainstormer\Discovery\SummaryService::sheets($summary, $project['name'], $assetUrl, $p) !!}
                </div>
              </div>
            </div>
          @endforeach

          @if ($canEdit)
            <div class="bs-glass sticky bottom-4 z-10 flex flex-wrap items-center gap-3 rounded-bs-card p-4">
              <x-bstorm.button type="submit">Zapisz zmiany</x-bstorm.button>
              <label class="flex min-h-11 items-center gap-2"><input type="checkbox" name="add_page" value="1" class="size-5"> Dodaj nową stronę</label>
              <span class="text-sm text-bs-muted">Podgląd odświeża się po zapisie.</span>
            </div>
          @endif
        </form>
      </section>
    @endif
  </div>
@endsection
