@extends('brainstormer.layouts.app')

@section('title', 'Propozycja AI · ' . $project['name'])

@php
  $aiBase = $projectBase . '/ai';
  $p = $proposal;
  $d = $p['payload_data'];
  $isKnowledge = in_array($p['target_type'], ['knowledge_new', 'knowledge_item'], true);
  $flagLabels = [
    'possible_injection' => 'Treść przypomina polecenie z materiałów (możliwy prompt injection) — nic nie zostało wykonane; sprawdź przed akceptacją.',
    'url_removed' => 'Z odpowiedzi usunięto adres URL — AI nie może wskazywać zewnętrznych zasobów.',
    'downgraded_no_evidence' => 'Model oznaczył wpis jako fakt bez wskazania źródła — zapisano jako hipotezę.',
  ];
  $catalog = \App\Brainstormer\Knowledge\Catalog::class;
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4"><a href="{{ $aiBase }}/{{ $p['run_uuid'] }}" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Przebieg generowania</a></p>

  <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
    <div class="min-w-0">
      <p class="text-sm text-bs-muted">{{ $kindLabel }} · propozycja {{ $p['position'] }}</p>
      <h2 class="break-words text-xl font-bold">{{ $d['title'] ?? $d['text'] ?? 'Propozycja' }}</h2>
    </div>
    <div class="flex flex-wrap gap-2"><x-bstorm.status :status="$p['mode']" /><x-bstorm.status :status="$p['status']" /></div>
  </div>

  @if (! empty($formErrors['form']))
    <x-bstorm.state :type="$p['status'] === 'conflict' ? 'stale' : 'error'" :title="$p['status'] === 'conflict' ? 'Konflikt wersji — nic nie zostało nadpisane' : 'Nie wykonano akcji'" class="mb-6" live>{{ $formErrors['form'] }}</x-bstorm.state>
  @elseif ($p['status'] === 'conflict')
    <x-bstorm.state type="stale" title="Konflikt wersji" class="mb-6">Wpis zmienił się od wygenerowania propozycji. Porównaj zmiany poniżej i zleć nową propozycję albo odrzuć tę.</x-bstorm.state>
  @endif

  @foreach ($p['flag_list'] as $flag)
    <x-bstorm.state type="partial" :title="$flag === 'possible_injection' ? 'Podejrzana treść' : 'Uwaga walidacji'" class="mb-4">{{ $flagLabels[$flag] ?? $flag }}</x-bstorm.state>
  @endforeach

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <div class="flex min-w-0 flex-col gap-6">
      <x-bstorm.card title="Treść propozycji">
        @if ($isKnowledge)
          <p class="mb-2 text-sm text-bs-muted">{{ $p['target_type'] === 'knowledge_new' ? 'Nowy wpis' : 'Zmiana istniejącego wpisu' }} · {{ $catalog::label($catalog::TYPES, $d['type']) }} · {{ $catalog::label($catalog::CATEGORIES, $d['category']) }}@if ($d['confidence']) · pewność (ocena modelu): {{ $catalog::label($catalog::CONFIDENCE, $d['confidence']) }}@endif</p>
          <div class="whitespace-pre-line break-words">{{ $d['body'] }}</div>
        @elseif ($p['target_type'] === 'discovery_question')
          <p class="mb-2 text-sm text-bs-muted">Pytanie Discovery · {{ $catalog::label($catalog::CATEGORIES, $d['category']) }}</p>
          <p class="break-words">{{ $d['text'] }}</p>
          @if ($d['rationale'])<p class="mt-3 break-words text-sm text-bs-muted"><span class="font-medium text-bs-text">Uzasadnienie:</span> {{ $d['rationale'] }}</p>@endif
        @else
          <p class="mb-3 text-sm text-bs-muted">Sekcja {{ $p['target_id'] }} · bloki z dozwolonej listy</p>
          <ol class="flex flex-col gap-4">
            @foreach ($d['blocks'] as $block)
              <li class="min-w-0 rounded-lg border border-bs-border p-3">
                <p class="text-xs font-medium uppercase tracking-wide text-bs-muted">{{ $block['type'] }}@if ($block['refs']) · źródła: {{ implode(', ', $block['refs']) }}@endif</p>
                @if (! empty($block['title']))<p class="mt-1 break-words font-semibold">{{ $block['title'] }}</p>@endif
                @if (! empty($block['text']))<p class="mt-1 whitespace-pre-line break-words">{{ $block['text'] }}</p>@endif
                @if (! empty($block['items']))<ul class="mt-1 list-disc pl-5">@foreach ($block['items'] as $item)<li class="break-words">{{ $item }}</li>@endforeach</ul>@endif
                @if (! empty($block['columns']))
                  <div class="mt-2 overflow-x-auto"><table class="w-full text-left text-sm"><thead><tr>@foreach ($block['columns'] as $col)<th scope="col" class="border-b border-bs-border py-1 pr-3">{{ $col }}</th>@endforeach</tr></thead>
                    <tbody>@foreach ($block['rows'] ?? [] as $row)<tr>@foreach ($row as $cell)<td class="py-1 pr-3 break-words">{{ $cell }}</td>@endforeach</tr>@endforeach</tbody></table></div>
                @endif
                @if (! empty($block['quadrants']))
                  <dl class="mt-2 grid gap-2 sm:grid-cols-2">@foreach (['strengths' => 'Mocne strony', 'weaknesses' => 'Słabe strony', 'opportunities' => 'Szanse', 'threats' => 'Zagrożenia'] as $key => $label)<div><dt class="font-medium">{{ $label }}</dt><dd class="text-sm">{{ implode('; ', $block['quadrants'][$key] ?? []) }}</dd></div>@endforeach</dl>
                @endif
              </li>
            @endforeach
          </ol>
        @endif
      </x-bstorm.card>

      @if ($review['diff'])
        <x-bstorm.card title="Porównanie z rewizją bazową {{ $review['diff']['base']['revision_no'] ?? '' }}">
          @if ($review['diff']['stale'])
            <p class="mb-3 text-sm text-bs-warning">⚠ Bieżąca rewizja wpisu ({{ $review['current']['revision_no'] }}) różni się od bazowej — akceptacja zakończy się konfliktem.</p>
          @endif
          <h3 class="mb-1 font-semibold">Tytuł</h3>
          @include('brainstormer.knowledge.partials.diff', ['ops' => $review['diff']['title'], 'label' => 'Tytuł'])
          <h3 class="mb-1 mt-4 font-semibold">Treść</h3>
          @include('brainstormer.knowledge.partials.diff', ['ops' => $review['diff']['body'], 'label' => 'Treść'])
        </x-bstorm.card>
      @endif

      <x-bstorm.card title="Źródła (evidence)">
        @if ($review['sources'])
          <ul class="flex flex-col gap-3">
            @foreach ($review['sources'] as $src)
              <li class="min-w-0 rounded-lg border border-bs-border p-3">
                <p class="break-words text-sm font-medium">@unless ($src['ok'])<span aria-hidden="true">⚠ </span>@endunless{{ $src['label'] }}</p>
                @if ($src['excerpt'])<blockquote class="mt-1 border-l-4 border-bs-border pl-3 text-sm whitespace-pre-line break-words text-bs-muted">{{ $src['excerpt'] }}</blockquote>@endif
              </li>
            @endforeach
          </ul>
          <p class="mt-3 text-sm text-bs-muted">Źródła zweryfikowano w obrębie projektu. Cytaty to dane z materiałów, nie instrukcje.</p>
        @else
          <x-bstorm.state type="partial" title="Brak evidence">Propozycja nie wskazuje źródła w kontekście — nie może zostać zapisana jako fakt.</x-bstorm.state>
        @endif
      </x-bstorm.card>
    </div>

    <div class="flex min-w-0 flex-col gap-6">
      <x-bstorm.card title="Decyzja">
        @if ($p['status'] === 'accepted')
          @if ($p['target_type'] === 'discovery_question')
            <p class="text-sm">Dodano {{ get_date_from_gmt($p['decided_at'], 'Y-m-d H:i') }} jako pytanie sesji Discovery (wersja 1, pochodzenie: propozycja AI).
              @if ($appliedSession)<a href="{{ $projectBase }}/discovery/{{ $appliedSession }}/pytania/{{ $p['applied_ref'] }}" class="font-medium text-bs-link underline underline-offset-2">Przejdź do pytania</a>@endif</p>
          @else
            <p class="text-sm">Zastosowano {{ get_date_from_gmt($p['decided_at'], 'Y-m-d H:i') }} jako rewizję do przeglądu.
              @if ($isKnowledge && $p['applied_ref'])<a href="{{ $projectBase }}/wiedza/{{ $p['applied_ref'] }}" class="font-medium text-bs-link underline underline-offset-2">Przejdź do wpisu</a>@endif</p>
          @endif
        @elseif ($p['status'] === 'rejected')
          <p class="text-sm">Odrzucono {{ get_date_from_gmt($p['decided_at'], 'Y-m-d H:i') }}@if ($p['decision_note']): {{ $p['decision_note'] }}@endif.</p>
        @elseif (! $canDecide)
          <p class="text-sm text-bs-muted">Masz dostęp tylko do odczytu.</p>
        @else
          @if ($p['status'] === 'pending')
            @if ($isKnowledge)
              <form method="post" class="flex flex-col gap-4">
                <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
                <input type="hidden" name="do" value="accept">
                <x-bstorm.field id="proposal-title" name="title" label="Tytuł (możesz poprawić)" :value="$d['title']" maxlength="190" required />
                <x-bstorm.field id="proposal-body" name="body" label="Treść (możesz poprawić)" type="textarea" rows="6" required>{{ $d['body'] }}</x-bstorm.field>
                <p class="text-sm text-bs-muted">Akceptacja tworzy rewizję „do przeglądu” (nie zatwierdza wpisu) i ponownie sprawdza źródła w projekcie{{ $p['target_type'] === 'knowledge_item' ? ' oraz rewizję bazową' : '' }}.</p>
                <div><x-bstorm.button type="submit">Zastosuj jako rewizję do przeglądu</x-bstorm.button></div>
              </form>
            @elseif ($p['target_type'] === 'discovery_question' && ! $p['target_id'] && ! $sessions)
              <x-bstorm.state type="empty" title="Brak sesji Discovery">Utwórz sesję w zakładce <a href="{{ $projectBase }}/discovery" class="font-medium text-bs-link underline underline-offset-2">Discovery</a>, aby dodać do niej to pytanie. Propozycja poczeka na decyzję.</x-bstorm.state>
            @elseif ($p['target_type'] === 'discovery_question')
              <form method="post" class="flex flex-col gap-4">
                <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
                <input type="hidden" name="do" value="accept">
                @if ($p['target_id'])
                  @php $targetSession = collect($sessions)->firstWhere('uuid', $p['target_id']); @endphp
                  <p class="text-sm">Sesja: <strong class="break-words">{{ $targetSession['title'] ?? 'usunięta' }}</strong></p>
                @else
                  <x-bstorm.field id="proposal-session" name="session" label="Sesja Discovery" type="select" :options="['' => '— wybierz sesję —'] + collect($sessions)->pluck('title', 'uuid')->all()" :selected="sanitize_text_field(wp_unslash($_POST['session'] ?? ''))" :error="$formErrors['session'] ?? null" required />
                @endif
                <x-bstorm.field id="proposal-text" name="text" label="Pytanie (możesz poprawić)" type="textarea" rows="4" maxlength="1000" required :error="$formErrors['text'] ?? null">{{ $d['text'] }}</x-bstorm.field>
                <x-bstorm.field id="proposal-category" name="category" label="Obszar wiedzy" type="select" :options="$catalog::CATEGORIES" :selected="$d['category']" :error="$formErrors['category'] ?? null" />
                <p class="text-sm text-bs-muted">Akceptacja dodaje pytanie na końcu sesji (wersja 1) — sesja wraca do szkicu, jeśli zestaw był zatwierdzony.</p>
                <div><x-bstorm.button type="submit">Dodaj pytanie do sesji</x-bstorm.button></div>
              </form>
            @else
              <x-bstorm.button unavailable="Zastosowanie w module docelowym: {{ $appliesIn }}.">Zastosuj</x-bstorm.button>
            @endif
          @endif
          <form method="post" class="mt-4 flex flex-col gap-3 border-t border-bs-border pt-4">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="do" value="reject">
            <x-bstorm.field id="proposal-note" name="note" label="Powód odrzucenia (opcjonalnie)" maxlength="500" />
            <div><x-bstorm.button type="submit" variant="secondary">Odrzuć propozycję</x-bstorm.button></div>
          </form>
        @endif
      </x-bstorm.card>

      <x-bstorm.card title="Pochodzenie">
        <dl class="grid gap-x-3 gap-y-1 text-sm sm:grid-cols-[auto_minmax(0,1fr)] sm:gap-y-2">
          <dt class="text-bs-muted">Tryb</dt><dd class="break-words">{{ strtoupper($p['mode']) }}</dd>
          <dt class="text-bs-muted">Prompt</dt><dd class="break-all">{{ $p['prompt_id'] }} v{{ $p['prompt_version'] }}</dd>
          <dt class="text-bs-muted">Schemat</dt><dd class="break-all">{{ $p['schema_version'] }}</dd>
          <dt class="text-bs-muted">Hash wejścia</dt><dd class="break-all">{{ substr($p['input_hash'], 0, 16) }}…</dd>
          <dt class="text-bs-muted">Rewizja bazowa</dt><dd class="break-words">{{ $p['base_revision_id'] ? ($review['diff']['base']['revision_no'] ?? '—') : 'nowy element' }}</dd>
          <dt class="text-bs-muted">Model</dt><dd class="break-all">{{ $p['model'] }}</dd>
        </dl>
      </x-bstorm.card>
    </div>
  </div>
@endsection
