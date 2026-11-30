@extends('brainstormer.layouts.app')

@section('title', 'FigJam · ' . $session['title'])

@php
  $figjamBase = $projectBase . '/discovery/' . $session['uuid'] . '/figjam';
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.discovery.partials.session-nav', ['sessionTab' => 'figjam'])

  <div class="mb-6 max-w-3xl text-bs-muted">
    <p>Warsztat w FigJam jest opcjonalny — Discovery działa w całości w aplikacji. Wymiana odbywa się przez plik i prywatny plugin FigJam uruchamiany przez prowadzącego. Aplikacja nie łączy się z Figmą i niczego nie wysyła.</p>
    <ol class="mt-3 list-decimal space-y-1 pl-5">
      <li>Pobierz plik eksportu i wczytaj go w pluginie „Brainstormer Discovery” na wybranym boardzie — plugin pokaże, co utworzy lub zaktualizuje.</li>
      <li>Uczestnicy wpisują odpowiedzi w karteczkach „Odpowiedź” pod pytaniami.</li>
      <li>W pluginie wybierz „Zbierz odpowiedzi”, pobierz plik i wczytaj go poniżej — przed zapisem zobaczysz podgląd i rozstrzygniesz konflikty.</li>
    </ol>
  </div>

  <x-bstorm.state type="unconfigured" title="Integracja live z FigJam niezweryfikowana" class="mb-6">
    Kontrakt pliku i logika pluginu są przetestowane lokalnie (fixture). Round-trip na prawdziwym boardzie wymaga instalacji pluginu w Figma desktop i testowego boardu — do tego czasu traktuj wymianę jako przygotowaną, ale niepotwierdzoną.
  </x-bstorm.state>

  <div class="grid gap-6 xl:grid-cols-2">
    <x-bstorm.card title="1. Eksport na board">
      @if (! empty($formErrors['export']))
        <x-bstorm.state type="error" title="Nie przygotowano pliku" class="mb-4" live>{{ $formErrors['export'] }}</x-bstorm.state>
      @endif
      @if (! $canEdit)
        <p class="text-sm text-bs-muted">Przygotowanie eksportu wymaga roli edytora.</p>
      @elseif (! $session['set_approved'])
        <x-bstorm.state type="partial" title="Zestaw niezatwierdzony">
          Na board trafia wyłącznie zatwierdzony zestaw pytań. <a href="{{ $projectBase }}/discovery/{{ $session['uuid'] }}" class="font-medium text-bs-link underline underline-offset-2">Zatwierdź zestaw</a>
        </x-bstorm.state>
      @else
        <form method="post" action="{{ $figjamBase }}" class="flex flex-col gap-4" novalidate>
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
          <x-bstorm.field id="fj-file-key" name="file_key" label="Klucz boardu (opcjonalnie)" maxlength="64" :value="$old['file_key'] ?? ''" :error="$formErrors['file_key'] ?? null"
            hint="Fragment adresu boardu w Figmie, zaraz po „/board/”. Podaj przy ponownym eksporcie na ten sam board — plugin zaktualizuje własne karteczki zamiast tworzyć nowe." />
          <div><x-bstorm.button type="submit">Pobierz plik dla pluginu</x-bstorm.button></div>
        </form>
      @endif
    </x-bstorm.card>

    <x-bstorm.card title="2. Import odpowiedzi">
      @if (! $canEdit)
        <p class="text-sm text-bs-muted">Import wymaga roli edytora. Historię wymiany widzisz poniżej.</p>
      @else
        @if (! empty($formErrors['import']))
          <x-bstorm.state type="error" title="{{ $formErrors['import'] }}" class="mb-4" live>
            @if ($rejected)
              <ul class="list-disc space-y-1 pl-5">
                @foreach ($rejected as $detail)
                  <li class="break-words">{{ $detail }}</li>
                @endforeach
              </ul>
            @endif
            <span class="mt-2 block">Nic nie zostało zapisane.</span>
          </x-bstorm.state>
        @endif
        <form method="post" action="{{ $figjamBase }}/import" enctype="multipart/form-data" class="flex flex-col gap-4" novalidate>
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
          <div class="flex min-w-0 flex-col gap-1.5">
            <label for="fj-file" class="font-medium">Plik z pluginu (.json, do 2 MiB)</label>
            <input id="fj-file" name="file" type="file" accept="application/json,.json" aria-describedby="fj-file-hint" class="min-h-11 w-full rounded-lg border border-bs-border-strong bg-bs-surface px-3 py-2">
            <p id="fj-file-hint" class="text-sm text-bs-muted">Plik musi pochodzić z tej sesji (sprawdzane: schemat v1, projekt, sesja, pytania). Treść karteczek jest importowana wyłącznie jako zwykły tekst.</p>
          </div>
          <details>
            <summary class="inline-flex min-h-11 cursor-pointer items-center text-sm font-medium text-bs-link">…albo wklej zawartość pliku</summary>
            <div class="mt-2"><x-bstorm.field id="fj-json" name="json" label="Zawartość JSON" type="textarea" rows="6" /></div>
          </details>
          <div><x-bstorm.button type="submit">Wczytaj i pokaż podgląd</x-bstorm.button></div>
        </form>
      @endif
    </x-bstorm.card>
  </div>

  <x-bstorm.card title="Powiązane boardy" class="mt-6">
    @if ($bindings)
      <ul class="flex flex-col divide-y divide-bs-border">
        @foreach ($bindings as $b)
          <li class="flex min-w-0 flex-wrap justify-between gap-2 py-2 text-sm">
            <span class="min-w-0 break-all font-mono">{{ $b['file_key'] }}@if ($b['page_id']) · strona {{ $b['page_id'] }}@endif</span>
            <span class="text-bs-muted">zmapowane node: {{ $b['active_nodes'] }}@if ($b['missing_nodes']) · brak na boardzie: {{ $b['missing_nodes'] }}@endif · {{ get_date_from_gmt($b['updated_at'], 'Y-m-d H:i') }}</span>
          </li>
        @endforeach
      </ul>
    @else
      <x-bstorm.state type="empty" title="Brak powiązanego boardu">Powiązanie (mapa pytań i odpowiedzi ↔ node) powstaje przy pierwszym zastosowanym imporcie.</x-bstorm.state>
    @endif
  </x-bstorm.card>

  <x-bstorm.card title="Historia wymiany" class="mt-6">
    @if ($batches)
      <div class="relative overflow-x-auto">
        <table class="w-full min-w-[36rem] text-left text-sm">
          <caption class="sr-only">Pliki eksportu i importu — od najnowszego</caption>
          <thead class="text-bs-muted"><tr><th scope="col" class="py-2 pr-3 font-medium">Kierunek</th><th scope="col" class="py-2 pr-3 font-medium">Status</th><th scope="col" class="py-2 pr-3 font-medium">Zakres</th><th scope="col" class="py-2 pr-3 font-medium">Kiedy</th><th scope="col" class="py-2 font-medium">Akcja</th></tr></thead>
          <tbody class="divide-y divide-bs-border">
            @foreach ($batches as $b)
              @php $c = $b['summary_data']['counts'] ?? null; @endphp
              <tr>
                <td class="py-2 pr-3">{{ $b['direction'] === 'export' ? 'Eksport → FigJam' : 'Import ← FigJam' }}<span class="block break-all font-mono text-xs text-bs-muted">{{ substr($b['uuid'], 0, 8) }}</span></td>
                <td class="py-2 pr-3"><x-bstorm.status :status="$b['status']" :label="$b['status'] === 'partial' ? 'Zapisano częściowo' : null" /></td>
                <td class="py-2 pr-3">
                  @if ($b['direction'] === 'export')
                    {{ $b['summary_data']['questions'] ?? 0 }} pytań · zestaw v{{ $b['set_version'] }}
                  @elseif ($c)
                    nowe {{ $c['new'] }} · zmienione {{ $c['changed'] }} · konflikty {{ $c['conflict'] }} · bez zmian {{ $c['unchanged'] }}
                  @endif
                </td>
                <td class="py-2 pr-3">{{ get_date_from_gmt($b['created_at'], 'Y-m-d H:i') }}<span class="block text-bs-muted">{{ $b['author'] }}</span></td>
                <td class="py-2">
                  @if ($b['direction'] === 'export')
                    <a href="{{ $figjamBase }}/eksport/{{ $b['uuid'] }}/pobierz" class="text-bs-link underline underline-offset-2">Pobierz plik<span class="sr-only"> {{ substr($b['uuid'], 0, 8) }}</span></a>
                  @else
                    <a href="{{ $figjamBase }}/import/{{ $b['uuid'] }}" class="text-bs-link underline underline-offset-2">Podgląd<span class="sr-only"> importu {{ substr($b['uuid'], 0, 8) }}</span></a>
                  @endif
                </td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @else
      <x-bstorm.state type="empty" title="Brak wymiany">Nie przygotowano jeszcze żadnego pliku.</x-bstorm.state>
    @endif
  </x-bstorm.card>
@endsection
