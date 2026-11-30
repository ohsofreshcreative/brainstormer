@extends('brainstormer.layouts.app')

@section('title', 'Import z FigJam · ' . $session['title'])

@php
  $figjamBase = $projectBase . '/discovery/' . $session['uuid'] . '/figjam';
  $plan = $batch['plan_data'] ?? ['items' => [], 'warnings' => [], 'counts' => []];
  $counts = $plan['counts'] ?? [];
  $result = $batch['summary_data']['result'] ?? null;
  $applied = $batch['status'] === 'applied';
  $pending = ! $applied && $canEdit;
  $flagLabels = [
    'question_suspicious' => 'Pytanie z boardu wygląda na instrukcję lub kod — zostanie zapisane tylko jako tekst.',
    'answer_suspicious' => 'Odpowiedź wygląda na instrukcję lub kod — zostanie zapisana tylko jako tekst, nic nie jest wykonywane.',
    'markup_removed' => 'Usunięto znaczniki HTML lub znaki sterujące.',
  ];
  $warningLabels = [
    'missing_on_board' => 'Brak node na boardzie (usunięty lub przeniesiony) — nic nie zostanie usunięte w aplikacji.',
    'question_deleted' => 'Pytanie usunięte w aplikacji — pozycja z boardu zostanie pominięta.',
    'not_on_board' => 'Pytanie z zestawu nie trafiło na board (eksport częściowy) — wyeksportuj ponownie, aby je dodać.',
    'no_answer_slot' => 'Pod pytaniem nie ma karteczki odpowiedzi pluginu.',
    'answer_cleared' => 'Karteczka odpowiedzi jest pusta, a w aplikacji jest odpowiedź — odpowiedź w aplikacji zostaje.',
    'question_cleared' => 'Treść pytania na boardzie jest pusta — pytanie w aplikacji zostaje.',
    'set_changed' => 'Zestaw pytań zmienił się od eksportu.',
  ];
  $decisionValue = fn (string $key) => $decisions[$key] ?? ($batch['summary_data']['decisions'][$key] ?? null);
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.discovery.partials.session-nav', ['sessionTab' => 'figjam'])

  <p class="mb-4"><a href="{{ $figjamBase }}" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Wymiana z FigJam</a></p>

  <div class="mb-6 flex flex-wrap items-center gap-3">
    <h2 class="text-xl font-semibold">Import z FigJam <span class="font-mono text-base text-bs-muted">{{ substr($batch['uuid'], 0, 8) }}</span></h2>
    <x-bstorm.status :status="$batch['status']" :label="$batch['status'] === 'partial' ? 'Zapisano częściowo' : null" />
  </div>

  <dl class="mb-6 grid grid-cols-[repeat(auto-fit,minmax(10rem,1fr))] gap-3">
    @foreach (['new' => 'Nowe odpowiedzi', 'changed' => 'Zmienione', 'conflict' => 'Konflikty', 'unchanged' => 'Bez zmian', 'question_changed' => 'Pytania zmienione', 'warnings' => 'Ostrzeżenia'] as $key => $label)
      <div class="rounded-lg border border-bs-border bg-bs-surface p-3">
        <dt class="text-sm text-bs-muted">{{ $label }}</dt>
        <dd class="text-2xl font-semibold">{{ ($counts[$key] ?? 0) + ($key === 'question_changed' ? ($counts['question_conflict'] ?? 0) : 0) }}</dd>
      </div>
    @endforeach
  </dl>

  @if ($applied && $result)
    <x-bstorm.state type="empty" title="Import zastosowany" class="mb-6">
      Utworzono {{ $result['answers_created'] }} i zaktualizowano {{ $result['answers_updated'] }} odpowiedzi, zmieniono {{ $result['questions_updated'] }} pytań, zachowano wersję aplikacji w {{ $result['kept_app'] }} przypadkach, oznaczono {{ $result['missing_marked'] }} brakujących node.
      @if ($batch['applier']) Zastosował(a): {{ $batch['applier'] }}, {{ get_date_from_gmt($batch['applied_at'], 'Y-m-d H:i') }}.@endif
      Ponowne wczytanie tego pliku niczego nie zmieni.
    </x-bstorm.state>
  @elseif ($batch['status'] === 'partial')
    <x-bstorm.state type="partial" title="Część pozycji pominięto" class="mb-6">Pominięte pozycje zmieniły się w trakcie zapisu. Zatwierdź podgląd ponownie — zapisane już zmiany nie zostaną zduplikowane.</x-bstorm.state>
  @elseif (! $canEdit)
    <p class="mb-6 text-bs-muted">Podgląd tylko do odczytu — zastosowanie importu wymaga roli edytora.</p>
  @endif

  @if (! empty($formErrors['decisions']) || ! empty($formErrors['apply']))
    <x-bstorm.state type="error" title="Nie zastosowano importu" class="mb-6" live>{{ $formErrors['decisions'] ?? $formErrors['apply'] }}</x-bstorm.state>
  @endif

  @if ($plan['warnings'])
    <x-bstorm.card title="Ostrzeżenia" class="mb-6">
      <ul class="flex flex-col gap-2">
        @foreach ($plan['warnings'] as $w)
          <li class="flex min-w-0 flex-col gap-0.5">
            <span><span aria-hidden="true">⚠</span> {{ $warningLabels[$w['type']] ?? $w['type'] }}@if ($w['type'] === 'set_changed') (board: v{{ $w['board'] }}, aplikacja: v{{ $w['app'] }})@endif</span>
            @if (! empty($w['text']))<span class="break-words text-sm text-bs-muted">„{{ $w['text'] }}”@if (! empty($w['node'])) · node {{ $w['node'] }}@endif</span>@endif
          </li>
        @endforeach
      </ul>
    </x-bstorm.card>
  @endif

  <form method="post" action="{{ $figjamBase }}/import/{{ $batch['uuid'] }}">
    @if ($pending)
      <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
      <input type="hidden" name="plan_hash" value="{{ $batch['plan_hash'] }}">
    @endif

    <ol class="flex flex-col gap-4">
      @foreach ($plan['items'] as $i => $item)
        @php
          $needsQ = in_array($item['question_status'], ['changed', 'conflict'], true);
          $needsA = $item['answer_status'] === 'conflict';
        @endphp
        <li>
          <x-bstorm.card>
            <div class="mb-3 flex flex-wrap items-center gap-2">
              <span class="font-mono text-sm text-bs-muted">#{{ $i + 1 }}</span>
              <x-bstorm.status :status="$item['answer_status']" :label="match ($item['answer_status']) { 'new' => 'Nowa odpowiedź', 'changed' => 'Zmieniona odpowiedź', 'conflict' => 'Konflikt odpowiedzi', 'unchanged' => 'Odpowiedź bez zmian', default => null }" />
              @if ($needsQ)
                <x-bstorm.status :status="$item['question_status']" :label="$item['question_status'] === 'conflict' ? 'Konflikt treści pytania' : 'Pytanie zmienione na boardzie'" />
              @endif
            </div>
            <p class="mb-3 break-words font-medium">{{ $item['question_text'] }}</p>

            @if ($item['flags'])
              <ul class="mb-3 flex flex-col gap-1 text-sm text-bs-warning">
                @foreach ($item['flags'] as $flag)
                  <li><span aria-hidden="true">⚠</span> {{ $flagLabels[$flag] ?? $flag }}</li>
                @endforeach
              </ul>
            @endif

            @if ($needsQ)
              <fieldset class="mb-4 rounded-lg border border-bs-border p-3">
                <legend class="px-1 font-medium">Treść pytania</legend>
                <div class="grid gap-3 md:grid-cols-2">
                  <div class="min-w-0"><p class="text-sm text-bs-muted">W aplikacji (v{{ $item['question_version'] }})</p><p class="whitespace-pre-line break-words">{{ $item['question_text'] }}</p></div>
                  <div class="min-w-0"><p class="text-sm text-bs-muted">Na boardzie (z eksportu v{{ $item['question_board_version'] }})</p><p class="whitespace-pre-line break-words">{{ $item['question_board'] }}</p></div>
                </div>
                @if ($pending)
                  <div class="mt-3 flex flex-wrap gap-4">
                    @foreach (['app' => 'Zostaw treść z aplikacji', 'board' => 'Przyjmij treść z boardu (nowa wersja pytania)'] as $value => $label)
                      <label class="inline-flex min-h-11 items-center gap-2"><input type="radio" name="decisions[q:{{ $item['question'] }}]" value="{{ $value }}" @checked($decisionValue('q:' . $item['question']) === $value) required> {{ $label }}</label>
                    @endforeach
                  </div>
                @elseif ($decisionValue('q:' . $item['question']))
                  <p class="mt-2 text-sm text-bs-muted">Decyzja: {{ $decisionValue('q:' . $item['question']) === 'board' ? 'treść z boardu' : 'treść z aplikacji' }}</p>
                @endif
              </fieldset>
            @endif

            @if ($item['answer_status'] !== 'no_slot')
              <div @class(['grid gap-3 md:grid-cols-2', 'rounded-lg border border-bs-warning p-3' => $needsA])>
                <div class="min-w-0">
                  <p class="text-sm text-bs-muted">Odpowiedź w aplikacji @if ($item['answer_app_version'])(v{{ $item['answer_app_version'] }})@endif</p>
                  <p class="whitespace-pre-line break-words">{{ $item['answer_app'] !== '' ? $item['answer_app'] : '—' }}</p>
                </div>
                <div class="min-w-0">
                  <p class="text-sm text-bs-muted">Na boardzie @if ($item['answer_base_version'])(wyeksportowano v{{ $item['answer_base_version'] }})@endif</p>
                  <p class="whitespace-pre-line break-words">{{ $item['answer_board'] !== '' ? $item['answer_board'] : '—' }}</p>
                </div>
              </div>
              @if ($needsA)
                @if ($pending)
                  <fieldset class="mt-3">
                    <legend class="font-medium">Odpowiedź zmieniona po obu stronach — którą wersję zachować?</legend>
                    <div class="mt-1 flex flex-wrap gap-4">
                      @foreach (['app' => 'Zostaw odpowiedź z aplikacji', 'board' => 'Przyjmij odpowiedź z boardu (nowa wersja)'] as $value => $label)
                        <label class="inline-flex min-h-11 items-center gap-2"><input type="radio" name="decisions[a:{{ $item['question'] }}]" value="{{ $value }}" @checked($decisionValue('a:' . $item['question']) === $value) required> {{ $label }}</label>
                      @endforeach
                    </div>
                  </fieldset>
                @elseif ($decisionValue('a:' . $item['question']))
                  <p class="mt-2 text-sm text-bs-muted">Decyzja: {{ $decisionValue('a:' . $item['question']) === 'board' ? 'odpowiedź z boardu' : 'odpowiedź z aplikacji' }}</p>
                @endif
              @endif
            @endif
          </x-bstorm.card>
        </li>
      @endforeach
    </ol>

    @if (! $plan['items'])
      <x-bstorm.state type="empty" title="Brak pozycji do zastosowania">Plik nie zawiera pytań z tej sesji, które są aktywne w aplikacji.</x-bstorm.state>
    @endif

    @if ($pending)
      <div class="mt-6 flex flex-wrap items-center gap-4">
        <x-bstorm.button type="submit">Zastosuj import</x-bstorm.button>
        <span class="text-sm text-bs-muted">Zapisane zostaną nowe i zmienione odpowiedzi oraz wybrane wersje. Nic nie jest usuwane; poprzednie wersje zostają w historii.</span>
      </div>
    @endif
  </form>
@endsection
