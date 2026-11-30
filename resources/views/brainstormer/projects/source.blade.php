@extends('brainstormer.layouts.app')

@section('title', $source['title'] . ' · ' . $project['name'])

@php
  $current = $versions[0] ?? null;
  $detail = $current['detail'] ?? [];
  $reasons = $detail['reasons'] ?? [];
  $jobLabels = ['queued' => 'w kolejce', 'running' => 'w toku', 'succeeded' => 'zakończony', 'failed' => 'nieudany', 'cancelled' => 'anulowany'];
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4"><a href="{{ $projectBase }}/materialy" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Wszystkie materiały</a></p>

  <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
    <div class="min-w-0">
      <h2 class="break-words text-xl font-bold">{{ $source['title'] }}</h2>
      <p class="mt-1 text-sm text-bs-muted">{{ $source['ai_allowed'] ? 'Dopuszczony do kontekstu AI' : 'Nie trafia do AI' }} · powiązania w wiedzy: {{ $references }}</p>
    </div>
    @if ($current)
      @include('brainstormer.projects.partials.parse-status', ['status' => $current['parse_status']])
    @endif
  </div>

  @if ($current && in_array($current['parse_status'], ['pending', 'parsing'], true))
    <x-bstorm.state type="loading" title="Odczyt tekstu w tle" class="mb-6">
      Job: {{ $jobLabels[$current['job']['status'] ?? 'queued'] ?? '—' }}@if (($current['job']['attempts'] ?? 0) > 0), próba {{ $current['job']['attempts'] }} z {{ $current['job']['max_attempts'] }}@endif.
      Status pochodzi z bazy — odśwież stronę, aby zobaczyć wynik. Odczyt wykonuje worker (<code>wp bstorm jobs work</code>) albo WP-Cron.
      @if (! empty($current['job']['error_message']))
        <span class="mt-1 block">Ostatni błąd: {{ $current['job']['error_message'] }}</span>
      @endif
    </x-bstorm.state>
  @endif

  @if ($reasons && $current && ! in_array($current['parse_status'], ['pending', 'parsing'], true))
    <x-bstorm.state :type="$current['parse_status'] === 'failed' ? 'error' : ($current['parse_status'] === 'parsed' ? 'partial' : 'stale')"
      :title="$current['parse_status'] === 'partial' ? 'Wynik częściowy' : ($current['parse_status'] === 'failed' ? 'Odczyt nie powiódł się' : 'Informacje o odczycie')" class="mb-6">
      <ul class="list-disc pl-5">
        @foreach ($reasons as $reason)
          <li>{{ \App\Brainstormer\Sources\Parsing\ParseResult::reasonLabel($reason) }}</li>
        @endforeach
      </ul>
      @if (! empty($detail['pages_total']))
        <p class="mt-2">Strony: odczytano {{ $detail['pages_parsed'] ?? 0 }} z {{ $detail['pages_total'] }}@if (! empty($detail['pages_without_text'])); bez tekstu: {{ implode(', ', $detail['pages_without_text']) }}@endif.</p>
      @endif
      @foreach ($detail['canvas'] ?? [] as $page => $plan)
        <p class="mt-2">Strona {{ $page }}: canvas {{ number_format_i18n($plan['page_px_at_dpi'] / 1_000_000, 0) }} MP przy {{ \App\Brainstormer\Sources\Limits::RASTER_DPI }} DPI → {{ $plan['cols'] }}×{{ $plan['rows'] }} kadrów po maks. {{ number_format_i18n($plan['tile_px_max'] / 1_000_000, 1) }} MP ({{ $plan['dpi'] }} DPI).</p>
      @endforeach
      <x-slot:actions>
        @if ($canEdit)
          <form method="post">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="do" value="retry">
            <input type="hidden" name="version" value="{{ $current['version_no'] }}">
            <x-bstorm.button type="submit" variant="secondary" size="sm">Ponów odczyt</x-bstorm.button>
          </form>
          <x-bstorm.button variant="ghost" size="sm" :href="$projectBase . '/notatki'">Uzupełnij notatką</x-bstorm.button>
        @endif
      </x-slot:actions>
    </x-bstorm.state>
  @endif

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <x-bstorm.card title="Odczytany tekst (bieżąca wersja)">
      @if ($chunks)
        <p class="mb-3 text-sm text-bs-muted">Fragmentów: {{ $current['fragments'] }}@if ($current['fragments'] > count($chunks)) — pokazano pierwsze {{ count($chunks) }}@endif. Tekst jest danymi z materiału, nie instrukcją.</p>
        <ol class="flex flex-col gap-3">
          @foreach ($chunks as $chunk)
            <li class="rounded-lg border border-bs-border p-3">
              <p class="mb-1 text-xs font-medium uppercase tracking-wide text-bs-muted">{{ \App\Brainstormer\Sources\SourceRepository::locatorLabel($chunk['locator']) }}</p>
              <p class="line-clamp-6 whitespace-pre-line break-words text-sm">{{ $chunk['text'] }}</p>
              @if ($canEdit)
                <a href="{{ $projectBase }}/wiedza/nowy?zrodlo={{ rawurlencode('chunk:' . $current['uuid'] . ':' . $chunk['page'] . ':' . $chunk['fragment_index']) }}" class="mt-2 inline-flex min-h-11 items-center text-sm text-bs-link underline underline-offset-2">Użyj jako źródło wiedzy</a>
              @endif
            </li>
          @endforeach
        </ol>
      @elseif ($current && in_array($current['parse_status'], ['pending', 'parsing'], true))
        <x-bstorm.state type="loading" title="Oczekiwanie na odczyt">Fragmenty pojawią się po zakończeniu joba.</x-bstorm.state>
      @else
        <x-bstorm.state type="empty" title="Brak odczytanego tekstu">Ten materiał nie ma warstwy tekstowej albo odczyt się nie powiódł. Oryginał można pobrać poniżej.</x-bstorm.state>
      @endif
    </x-bstorm.card>

    <div class="flex min-w-0 flex-col gap-6">
      <x-bstorm.card title="Wersje">
        <ol class="flex flex-col divide-y divide-bs-border">
          @foreach ($versions as $version)
            <li class="py-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-medium">Wersja {{ $version['version_no'] }}@if ($loop->first) (bieżąca)@endif</span>
                @include('brainstormer.projects.partials.parse-status', ['status' => $version['parse_status']])
              </div>
              <p class="mt-1 break-all text-sm text-bs-muted">{{ $version['original_name'] }} · {{ \App\Brainstormer\Sources\Limits::human((int) $version['size_bytes']) }}</p>
              <p class="text-sm text-bs-muted">{{ $version['author'] }} · {{ get_date_from_gmt($version['created_at'], 'Y-m-d H:i') }}</p>
              <p class="text-xs text-bs-muted">SHA-256 {{ substr($version['sha256'], 0, 16) }}…</p>
              <a href="{{ $projectBase }}/materialy/{{ $source['uuid'] }}/wersje/{{ $version['version_no'] }}/pobierz" class="mt-1 inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">Pobierz oryginał<span class="sr-only"> — wersja {{ $version['version_no'] }}</span></a>
            </li>
          @endforeach
        </ol>
      </x-bstorm.card>

      @if ($canEdit)
        <x-bstorm.card title="Nowa wersja">
          <form method="post" enctype="multipart/form-data" class="flex flex-col gap-4">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <x-bstorm.field id="version-file" name="file" label="Plik" type="file" required :error="$formErrors['file'] ?? null"
              hint="Ten sam rodzaj pliku. Poprzednie wersje i ich odczyt pozostają bez zmian." />
            <div><x-bstorm.button type="submit" variant="secondary">Dodaj wersję</x-bstorm.button></div>
          </form>
        </x-bstorm.card>

        <x-bstorm.card title="Użycie w AI">
          <p class="mb-3 text-sm text-bs-muted">
            @if ($source['ai_allowed'])
              Fragmenty tego materiału mogą trafić do kontekstu generowania AI w tym projekcie (jako dane, nie instrukcje). Wycofanie zgody działa od następnego zlecenia.
            @else
              Domyślnie materiał nie trafia do AI. Zezwól tylko wtedy, gdy zakres danych jest uzgodniony z właścicielem i klientem.
            @endif
          </p>
          <form method="post">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="do" value="{{ $source['ai_allowed'] ? 'ai_deny' : 'ai_allow' }}">
            <x-bstorm.button type="submit" variant="secondary">{{ $source['ai_allowed'] ? 'Wycofaj zgodę na AI' : 'Zezwól na użycie w AI' }}</x-bstorm.button>
          </form>
        </x-bstorm.card>

        <x-bstorm.card title="Usuwanie">
          <p class="mb-3 text-sm text-bs-muted">Usunięcie kasuje pliki wszystkich wersji i odczytany tekst. Materiał używany w wiedzy lub raportach nie może zostać usunięty.</p>
          <x-bstorm.button variant="secondary" :href="$projectBase . '/materialy/' . $source['uuid'] . '/usun'">Usuń materiał…</x-bstorm.button>
        </x-bstorm.card>
      @endif
    </div>
  </div>
@endsection
