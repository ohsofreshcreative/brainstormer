{{-- Stan konfiguracji AI (bez sekretów): tryb, live/unconfigured z listą brakujących nazw, model, budżet doby. --}}
@if ($ai['state'] === 'fixture')
  <x-bstorm.state type="partial" title="Tryb testowy FIXTURE — odpowiedzi syntetyczne">
    Generowanie działa na deterministycznych odpowiedziach testowych, oznaczonych FIXTURE w każdym przebiegu i propozycji. To nie jest wynik modelu.
    AI live: <strong>nieskonfigurowane</strong>@if ($ai['live_missing']) (brak: {{ implode(', ', $ai['live_missing']) }})@endif.
  </x-bstorm.state>
@elseif ($ai['state'] === 'unconfigured')
  <x-bstorm.state type="unconfigured" title="AI live nieskonfigurowane">
    Generowanie jest zablokowane — nie podstawiamy przykładowych wyników. Brakuje: {{ implode(', ', $ai['missing']) }}. Konfiguracja wyłącznie po stronie serwera (wp-config.php), decyzję o dostawcy podejmuje właściciel.
  </x-bstorm.state>
@elseif ($ai['state'] === 'off')
  <x-bstorm.state type="unconfigured" title="Generowanie AI wyłączone">Tryb AI jest wyłączony w konfiguracji serwera.</x-bstorm.state>
@else
  <x-bstorm.state type="partial" title="AI live aktywne">
    Format {{ $ai['format'] }}, model {{ $ai['model'] }}. Budżet doby (UTC): wydano {{ number_format_i18n($ai['budget']['spent_usd'], 4) }} z {{ number_format_i18n($ai['budget']['daily_usd'], 2) }} USD;
    projekt: {{ number_format_i18n((float) $ai['budget']['project_spent_usd'], 4) }} z {{ number_format_i18n($ai['budget']['project_daily_usd'], 2) }} USD.
  </x-bstorm.state>
@endif
<p class="mt-2 text-sm text-bs-muted">Limity: kontekst {{ number_format_i18n($ai['limits']['context']) }} tokenów, odpowiedź {{ number_format_i18n($ai['limits']['output']) }} tokenów, czas {{ $ai['limits']['timeout'] }} s.</p>
