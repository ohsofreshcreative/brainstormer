@extends('brainstormer.layouts.app')

@section('title', 'Ustawienia')

@php
  $aiLabel = ['live' => 'Połączone', 'fixture' => 'Tryb testowy', 'unconfigured' => 'Niekompletna konfiguracja', 'off' => 'Wyłączone'][$ai['state']] ?? $ai['state'];
  $missingLabels = collect($ai['live_missing'])->map(fn ($m) => match (true) {
    str_starts_with($m, 'BSTORM_AI_FORMAT') => 'dostawca',
    str_starts_with($m, 'BSTORM_AI_ENDPOINT') => 'adres API',
    str_starts_with($m, 'BSTORM_AI_API_KEY') => 'klucz API',
    str_starts_with($m, 'BSTORM_AI_MODEL') => 'model',
    str_starts_with($m, 'BSTORM_AI_PRICE') => 'ceny',
    str_starts_with($m, 'BSTORM_AI_DATA_SCOPE') => 'akceptacja zakresu danych',
    default => $m,
  })->all();
  $aiTone = $ai['state'] === 'live' ? 'bg-bs-success-soft text-bs-success' : 'bg-bs-warning-soft text-bs-warning';
@endphp

@section('content')
  <header class="mb-8">
    <h1 class="text-2xl font-bold md:text-[2rem]">Ustawienia</h1>
    <p class="mt-1 text-bs-muted">Wygląd aplikacji i połączenia z usługami.</p>
  </header>

  @if ($flash)
    <x-bstorm.state type="success" :title="$flash" class="mb-6" live />
  @endif

  <div class="grid gap-6 xl:grid-cols-2">
    {{-- WYGLĄD — preferencja bieżącego użytkownika --}}
    <x-bstorm.card title="Wygląd">
      <form method="post" class="flex flex-col gap-6" data-bs-appearance>
        <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
        <input type="hidden" name="do" value="appearance">

        @if ($formError)
          <x-bstorm.state type="error" :title="$formError" live />
        @endif

        <fieldset>
          <legend class="mb-3 font-medium">Tryb</legend>
          <div class="grid gap-3 sm:grid-cols-3">
            @foreach ($themes as $value => $label)
              <label class="bs-glass flex min-h-14 cursor-pointer items-center gap-3 rounded-bs-control px-4 has-[:checked]:border-bs-accent has-[:checked]:bg-bs-accent-soft has-[:focus-visible]:outline has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-bs-focus">
                <input type="radio" name="theme" value="{{ $value }}" @checked($prefs['theme'] === $value) class="sr-only" data-bs-preview="theme">
                <span aria-hidden="true" @class([
                  'size-6 shrink-0 rounded-full border border-bs-border-strong',
                  'bg-[#faf8ff]' => $value === 'light',
                  'bg-[#18162b]' => $value === 'dark',
                  'bg-[linear-gradient(135deg,#faf8ff_50%,#18162b_50%)]' => $value === 'system',
                ])></span>
                <span class="font-medium">{{ $label }}</span>
              </label>
            @endforeach
          </div>
        </fieldset>

        <fieldset>
          <legend class="mb-3 font-medium">Kolor akcentu</legend>
          <div class="flex flex-wrap gap-3">
            @foreach ($accents as $value => [$label, $hex])
              <label class="group relative cursor-pointer" title="{{ $label }}">
                <input type="radio" name="accent" value="{{ $value }}" @checked($prefs['accent'] === $value) class="peer sr-only" data-bs-preview="accent">
                <span aria-hidden="true" class="block size-11 rounded-full ring-2 ring-transparent ring-offset-2 ring-offset-bs-surface peer-checked:ring-bs-text peer-focus-visible:outline peer-focus-visible:outline-2 peer-focus-visible:outline-bs-focus/60" style="background: {{ $hex }}; box-shadow: 0 6px 18px -6px {{ $hex }}"></span>
                <span class="sr-only">{{ $label }}</span>
              </label>
            @endforeach
          </div>
          <p class="mt-3 text-sm text-bs-muted">Podgląd zmienia się od razu; zapis obowiązuje na wszystkich Twoich urządzeniach. Nie wpływa na wygląd raportów i PDF.</p>
        </fieldset>

        <fieldset>
          <legend class="mb-3 font-medium">Skala interfejsu</legend>
          <div class="grid gap-3 sm:grid-cols-4">
            @foreach ($scales as $value => $label)
              <label class="bs-glass flex min-h-14 cursor-pointer flex-col justify-center rounded-bs-control px-4 py-2 has-[:checked]:border-bs-accent has-[:checked]:bg-bs-accent-soft has-[:focus-visible]:outline has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-bs-focus">
                <input type="radio" name="scale" value="{{ $value }}" @checked($prefs['scale'] === (string) $value) class="sr-only" data-bs-preview="scale">
                <span class="font-medium">{{ $label }}</span>
                <span class="text-sm text-bs-muted">{{ $value }}%</span>
              </label>
            @endforeach
          </div>
          <p class="mt-3 text-sm text-bs-muted">Powiększa lub pomniejsza cały interfejs. Ustawienie z przeglądarki (Ctrl/⌘ +) nadal działa niezależnie.</p>
        </fieldset>

        <div><x-bstorm.button type="submit">Zapisz wygląd</x-bstorm.button></div>
      </form>
    </x-bstorm.card>

    {{-- INTEGRACJE --}}
    <div class="flex min-w-0 flex-col gap-6">
      <x-bstorm.card title="Integracja AI" id="ai">
        <div class="mb-4 flex flex-wrap items-center gap-3">
          <span class="rounded-full px-3 py-1 text-sm font-medium {{ $aiTone }}">{{ $aiLabel }}</span>
          @if ($ai['model'])
            <span class="text-sm text-bs-muted">{{ $ai['format'] }} · {{ $ai['model'] }}</span>
          @endif
          <span class="text-sm text-bs-muted">Klucz: {{ $ai['key_present'] ? 'ustawiony' : 'brak' }}</span>
        </div>

        @if ($ai['state'] === 'live')
          <p class="text-sm">Wydano dzisiaj: {{ number_format_i18n($ai['budget']['spent_usd'], 4) }} USD · limit dzienny: {{ $ai['budget']['daily_usd'] > 0 ? number_format_i18n($ai['budget']['daily_usd'], 2) . ' USD' : 'bez limitu' }} · na projekt: {{ $ai['budget']['project_daily_usd'] > 0 ? number_format_i18n($ai['budget']['project_daily_usd'], 2) . ' USD' : 'bez limitu' }}.</p>
        @else
          <p class="text-sm">
            @if ($ai['state'] === 'fixture')
              Generowanie działa na syntetycznych odpowiedziach testowych (oznaczonych FIXTURE).
            @endif
            @if ($missingLabels) Do połączenia z modelem brakuje: <span class="text-bs-muted">{{ implode(', ', $missingLabels) }}</span>. @endif
          </p>
        @endif

        @if ($isAdmin)
          @if ($contract)
            <x-bstorm.state :type="$contract['status'] === 'PASS' ? 'success' : ($contract['status'] === 'NOT_RUN' ? 'unconfigured' : 'error')" :title="'Test połączenia: ' . $contract['status']" class="mt-4" live>
              {{ $contract['message'] }}
              @isset($contract['http_status'])
                HTTP {{ $contract['http_status'] }} · tokeny {{ $contract['input_tokens'] }}/{{ $contract['output_tokens'] }} · {{ $contract['latency_ms'] }} ms
              @endisset
            </x-bstorm.state>
          @endif

          <div class="mt-4 flex flex-wrap gap-3">
            @if ($ai['state'] === 'live')
              <form method="post">
                <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
                <input type="hidden" name="do" value="ai_test">
                <x-bstorm.button type="submit" variant="secondary">Testuj połączenie</x-bstorm.button>
              </form>
            @else
              <x-bstorm.button variant="secondary" unavailable="Test wymaga trybu „Połączone” i kompletu pól poniżej.">Testuj połączenie</x-bstorm.button>
            @endif
          </div>

          <form method="post" class="mt-6 flex flex-col gap-5 border-t border-bs-border pt-6" autocomplete="off" data-bs-ai-form>
            <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
            <input type="hidden" name="do" value="ai_save">
            <h3 class="font-semibold">Połączenie</h3>

            @if ($aiErrors['form'] ?? null)
              <x-bstorm.state type="error" :title="$aiErrors['form']" live />
            @endif
            @if ($aiLocked)
              <p class="text-sm text-bs-muted">Część pól ustawiono na serwerze (<code>wp-config.php</code>) — mają pierwszeństwo i są tu tylko do odczytu.</p>
            @endif

            <fieldset @disabled(in_array('mode', $aiLocked, true))>
              <legend class="mb-2 font-medium">Tryb pracy</legend>
              <div class="grid gap-2 sm:grid-cols-3">
                @foreach (['live' => ['Połączone', 'prawdziwy model'], 'fixture' => ['Testowe', 'odpowiedzi syntetyczne'], 'off' => ['Wyłączone', 'bez generowania']] as $value => [$label, $hint])
                  <label class="bs-glass flex min-h-14 cursor-pointer flex-col justify-center rounded-bs-control px-4 py-2 has-[:checked]:border-bs-accent has-[:checked]:bg-bs-accent-soft has-[:focus-visible]:outline has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-bs-focus">
                    <input type="radio" name="mode" value="{{ $value }}" @checked(($aiForm['mode'] ?: $ai['mode']) === $value) class="sr-only">
                    <span class="font-medium">{{ $label }}</span><span class="text-sm text-bs-muted">{{ $hint }}</span>
                  </label>
                @endforeach
              </div>
              @if ($aiErrors['mode'] ?? null)<p class="mt-1 text-sm text-bs-danger">{{ $aiErrors['mode'] }}</p>@endif
            </fieldset>

            <div class="grid gap-4 sm:grid-cols-2">
              <x-bstorm.field id="ai-provider" name="provider" label="Dostawca" type="select" :selected="$aiForm['provider'] ?: 'anthropic'" :error="$aiErrors['provider'] ?? null"
                :options="collect($aiProviders)->map(fn ($p) => $p[0])->all()" data-bs-ai-provider :disabled="in_array('format', $aiLocked, true)" />
              <x-bstorm.field id="ai-model" name="model" label="Model" :value="$aiForm['model']" :error="$aiErrors['model'] ?? null" maxlength="120"
                placeholder="np. claude-opus-5-5" hint="Identyfikator z dokumentacji dostawcy." :disabled="in_array('model', $aiLocked, true)" />
            </div>

            <div data-bs-ai-endpoint @class(['hidden' => ($aiForm['provider'] ?: 'anthropic') !== 'custom'])>
              <x-bstorm.field id="ai-endpoint" name="endpoint" label="Adres API (https)" type="url" :value="$aiForm['endpoint']" :error="$aiErrors['endpoint'] ?? null"
                placeholder="https://…/v1/chat/completions" :disabled="in_array('endpoint', $aiLocked, true)" />
            </div>

            <div>
              <x-bstorm.field id="ai-key" name="api_key" label="Klucz API" type="password" :error="$aiErrors['api_key'] ?? null" autocomplete="new-password" spellcheck="false"
                :placeholder="$aiForm['key_hint'] !== null ? 'Ustawiony · …' . $aiForm['key_hint'] . ' — wpisz nowy, aby zmienić' : 'Wklej klucz'"
                hint="Zapisywany zaszyfrowany; po zapisaniu nie da się go odczytać ani podejrzeć w aplikacji." :disabled="in_array('api_key', $aiLocked, true)" />
              @if ($aiForm['key_unreadable'])
                <p class="mt-1 text-sm text-bs-warning">Zapisanego klucza nie da się odszyfrować (zmieniły się klucze w wp-config.php) — wklej go ponownie.</p>
              @endif
              @if ($aiForm['key_hint'] !== null)
                <label class="mt-2 flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="remove_key" value="1" class="size-5"> Usuń zapisany klucz</label>
              @endif
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
              <x-bstorm.field id="ai-price-in" name="price_in" label="Cena wejścia (USD / 1 mln tokenów)" inputmode="decimal" :value="$aiForm['price_in']" :error="$aiErrors['price_in'] ?? null" :disabled="in_array('price_in', $aiLocked, true)" />
              <x-bstorm.field id="ai-price-out" name="price_out" label="Cena wyjścia (USD / 1 mln tokenów)" inputmode="decimal" :value="$aiForm['price_out']" :error="$aiErrors['price_out'] ?? null" :disabled="in_array('price_out', $aiLocked, true)" />
              <x-bstorm.field id="ai-budget" name="daily_budget" label="Limit dzienny łącznie (USD)" inputmode="decimal" placeholder="bez limitu" :value="$aiForm['daily_budget']" :error="$aiErrors['daily_budget'] ?? null" :disabled="in_array('daily_budget', $aiLocked, true)" />
              <x-bstorm.field id="ai-budget-project" name="project_daily_budget" label="Limit dzienny na projekt (USD)" inputmode="decimal" placeholder="bez limitu" :value="$aiForm['project_daily_budget']" :error="$aiErrors['project_daily_budget'] ?? null" :disabled="in_array('project_daily_budget', $aiLocked, true)" />
            </div>
            <p class="-mt-2 text-sm text-bs-muted">Ceny z cennika dostawcy — służą do liczenia kosztów. Limity są opcjonalne: puste pole = bez limitu.</p>

            <label class="flex items-start gap-3">
              <input type="checkbox" name="data_scope_ack" value="1" @checked($aiForm['data_scope_ack']) class="mt-1 size-5 shrink-0" @disabled(in_array('data_scope_ack', $aiLocked, true))>
              <span>Akceptuję, że treści projektów (brief, odpowiedzi, wiedza i materiały oznaczone „AI dozwolone”) są wysyłane do wybranego dostawcy zgodnie z jego polityką danych.</span>
            </label>

            <div class="flex flex-wrap items-center gap-3">
              <x-bstorm.button type="submit">Zapisz ustawienia AI</x-bstorm.button>
              @if ($aiForm['updated_at'])
                <span class="text-sm text-bs-muted">Ostatnia zmiana: {{ get_date_from_gmt($aiForm['updated_at'], 'Y-m-d H:i') }}</span>
              @endif
            </div>
          </form>
        @endif
      </x-bstorm.card>

      <x-bstorm.card title="FigJam">
        <div class="mb-3 flex flex-wrap items-center gap-3">
          <span class="rounded-full bg-bs-success-soft px-3 py-1 text-sm font-medium text-bs-success">Wymiana plików działa</span>
          <span class="rounded-full bg-bs-warning-soft px-3 py-1 text-sm font-medium text-bs-warning">Nie sprawdzono na realnym boardzie</span>
        </div>
        <p class="text-sm">Plugin działa w Figma desktop bez dostępu do sieci i bez tokenów. Pytania przenosisz plikiem z zakładki Discovery → FigJam, a odpowiedzi wracają tą samą drogą z podglądem zmian.</p>
        <ol class="mt-3 list-decimal pl-5 text-sm text-bs-muted">
          <li>Pobierz i rozpakuj plugin.</li>
          <li>Figma desktop → Plugins → Development → Import plugin from manifest… → <code>manifest.json</code>.</li>
          <li>Uruchom „Brainstormer Discovery” na boardzie warsztatu.</li>
        </ol>
        @if ($canDownloadPlugin)
          <div class="mt-4"><x-bstorm.button variant="secondary" :href="\App\Brainstormer\Support\Config::url('ustawienia/figjam-plugin.zip')">Pobierz plugin FigJam</x-bstorm.button></div>
        @endif
      </x-bstorm.card>

      @if ($summaryDefaults)
        <x-bstorm.card title="Podsumowania warsztatu" id="podsumowania">
          <p class="mb-4 text-sm text-bs-muted">Domyślne tła i kolory dla PDF z podsumowaniem warsztatu we wszystkich projektach. Projekt może je zmienić u siebie.</p>
          @if ($summaryError)
            <x-bstorm.state type="error" :title="$summaryError" class="mb-4" live />
          @endif
          <form method="post" enctype="multipart/form-data" class="flex flex-col gap-5">
            <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
            <input type="hidden" name="do" value="summary_defaults">
            <div class="grid gap-6 md:grid-cols-2">
              @foreach (\App\Brainstormer\Discovery\SummaryDefaults::SLOTS as $slot => $label)
                @php($url = \App\Brainstormer\Discovery\SummaryDefaults::image((int) $summaryDefaults[$slot], false))
                <fieldset class="flex min-w-0 flex-col gap-3">
                  <legend class="mb-2 font-semibold">{{ $label }}</legend>
                  <div class="flex items-start gap-4">
                    <div class="flex h-28 w-20 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-bs-border bg-white bg-cover bg-center text-xs text-bs-muted" @if ($url) style="background-image: url('{{ $url }}')" @endif>@unless ($url) brak @endunless</div>
                    <div class="flex min-w-0 flex-col gap-2">
                      <label for="bg-{{ $slot }}" class="text-sm font-medium">{{ $url ? 'Zmień tło' : 'Wgraj tło' }}</label>
                      <input id="bg-{{ $slot }}" type="file" name="bg[{{ $slot }}]" accept=".png,.jpg,.jpeg,.webp" class="min-w-0 text-sm">
                      <p class="text-xs text-bs-muted">PNG/JPEG/WebP, pionowy A4 (2480×3508 px).</p>
                      @if ($url)
                        <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="remove[{{ $slot }}]" value="1" class="size-5"> Usuń tło</label>
                      @endif
                    </div>
                  </div>
                  <div class="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm">
                    <label class="flex min-h-11 items-center gap-2"><input type="color" name="colors[{{ $slot }}][text]" value="{{ ($summaryDefaults['colors'][$slot]['text'] ?? '') ?: '#1b1f24' }}" class="h-9 w-12 cursor-pointer rounded border border-bs-border-strong bg-transparent"> Tekst</label>
                    <label class="flex min-h-11 items-center gap-2"><input type="color" name="colors[{{ $slot }}][heading]" value="{{ ($summaryDefaults['colors'][$slot]['heading'] ?? '') ?: (($summaryDefaults['colors'][$slot]['text'] ?? '') ?: '#1b1f24') }}" class="h-9 w-12 cursor-pointer rounded border border-bs-border-strong bg-transparent"> {{ $slot === 'cover' ? 'Tytuł i akcenty' : 'Nagłówki i punktory' }}</label>
                  </div>
                </fieldset>
              @endforeach
            </div>
            <div><x-bstorm.button type="submit">Zapisz domyślny wygląd</x-bstorm.button></div>
          </form>
        </x-bstorm.card>
      @endif

      @if ($summaryPrompt)
        <x-bstorm.card title="Wytyczne AI do podsumowań warsztatu" id="wytyczne-ai">
          <p class="mb-4 text-sm text-bs-muted">Bazowe zasady są stałe. Twoje wytyczne AI dostaje na końcu instrukcji przy każdym generowaniu podsumowania, np. „pisz krócej”, „zwracaj się per Państwo”, „zawsze dodaj sekcję o budżecie”.</p>
          <form method="post" class="flex flex-col gap-3">
            <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
            <input type="hidden" name="do" value="summary_prompt">
            <x-bstorm.field id="prompt-extra" name="prompt_extra" label="Dodatkowe wytyczne" type="textarea" rows="12" :maxlength="\App\Brainstormer\Ai\Prompts::EXTRA_MAX"
              hint="Pisz zwykłym językiem, każda wytyczna w osobnej linii.">{{ $summaryPrompt['extra'] }}</x-bstorm.field>
            <div><x-bstorm.button type="submit">Zapisz wytyczne</x-bstorm.button></div>
          </form>
          <details class="mt-5 border-t border-bs-border pt-4">
            <summary class="cursor-pointer font-medium text-bs-link">Podgląd całej instrukcji dla AI</summary>
            <p class="mt-3 text-sm text-bs-muted">Dokładnie to dostaje model (oprócz notatek, briefu i schematu odpowiedzi). Wersja {{ $summaryPrompt['version'] }}.</p>
            <h3 class="mt-4 mb-1 text-sm font-semibold">Zasady ogólne (wszystkie generatory)</h3>
            <pre class="max-h-72 overflow-auto whitespace-pre-wrap rounded-lg border border-bs-border bg-bs-workspace p-3 text-sm">{{ $summaryPrompt['system'] }}</pre>
            <h3 class="mt-4 mb-1 text-sm font-semibold">Zadanie: podsumowanie warsztatu</h3>
            <pre class="max-h-96 overflow-auto whitespace-pre-wrap rounded-lg border border-bs-border bg-bs-workspace p-3 text-sm">{{ $summaryPrompt['task'] }}</pre>
          </details>
        </x-bstorm.card>
      @endif

      @if ($isAdmin && $renderer)
        <x-bstorm.card title="Eksport PDF">
          <div class="flex flex-wrap items-center gap-3">
            <span class="rounded-full px-3 py-1 text-sm font-medium {{ $renderer['ok'] ? 'bg-bs-success-soft text-bs-success' : 'bg-bs-danger-soft text-bs-danger' }}">{{ $renderer['ok'] ? 'Gotowy' : 'Niedostępny' }}</span>
            @if ($renderer['chrome'])
              <span class="text-sm text-bs-muted">Chrome {{ $renderer['chrome'] }}</span>
            @endif
          </div>
          <p class="mt-3 text-sm">{{ $renderer['message'] }}</p>
        </x-bstorm.card>
      @endif
    </div>
  </div>
@endsection
