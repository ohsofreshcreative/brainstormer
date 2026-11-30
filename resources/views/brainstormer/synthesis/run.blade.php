@extends('brainstormer.layouts.app')

@section('title', 'Przegląd syntezy · ' . $project['name'])

@php
  $summary = $run['summary_data'];
  $runBase = $synthesisBase . '/' . $run['uuid'];
  $pendingCount = $counts['status']['pending'] ?? 0;
  $kindTone = ['insight' => 'review', 'gap' => 'empty', 'contradiction' => 'open', 'followup' => 'new'];
  $typeTone = ['fact' => 'approved', 'hypothesis' => 'unknown', 'gap' => 'empty', 'recommendation' => 'review'];
  $outcomeLabels = ['accepted' => 'Zaakceptowano', 'already' => 'Już rozstrzygnięta — bez zmian', 'rejected' => 'Odrzucono', 'conflict' => 'Konflikt', 'error' => 'Błąd'];
  $filterUrl = fn (array $q) => $runBase . (($q = array_filter($q)) ? '?' . http_build_query($q) : '');
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4"><a href="{{ $synthesisBase }}" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Wszystkie syntezy</a></p>

  <div class="mb-2 flex flex-wrap items-center gap-3">
    <h2 class="text-xl font-semibold">Przegląd syntezy <span class="font-mono text-base text-bs-muted">{{ substr($run['uuid'], 0, 8) }}</span></h2>
    @if (! $isLatest)
      <x-bstorm.status status="stale" label="Istnieje nowsza synteza" />
    @endif
  </div>
  <p class="mb-6 text-bs-muted">Utworzona {{ get_date_from_gmt($run['created_at'], 'Y-m-d H:i') }} przez {{ $run['author'] }}. Akceptacja zapisuje i zatwierdza nową rewizję wspólnej wiedzy; odpowiedzi Discovery i dokumenty strategii pozostają bez zmian.</p>

  @if ($batchResults)
    <x-bstorm.card title="Wynik decyzji zbiorczej" class="mb-6" role="status">
      <ul class="flex flex-col gap-1">
        @foreach ($batchResults as $r)
          <li class="break-words">
            <x-bstorm.status :status="match ($r['outcome']) { 'accepted' => 'accepted', 'rejected' => 'rejected', 'conflict' => 'conflict', 'error' => 'failed', default => 'unchanged' }" :label="$outcomeLabels[$r['outcome']] ?? $r['outcome']" />
            <a href="#p-{{ $r['uuid'] }}" class="underline underline-offset-2">{{ $r['title'] }}</a>
            @if (! in_array($r['outcome'], ['accepted', 'rejected'], true)) <span class="text-sm text-bs-muted">— {{ $r['message'] }}</span>@endif
          </li>
        @endforeach
      </ul>
    </x-bstorm.card>
  @endif

  <section aria-labelledby="syn-summary" class="mb-6 min-w-0 bs-glass rounded-bs-card p-5">
    <h3 id="syn-summary" class="mb-3 text-lg font-semibold">Podsumowanie</h3>
    <dl class="mb-4 grid grid-cols-[repeat(auto-fit,minmax(9rem,1fr))] gap-3">
      @foreach (['fact' => 'Fakty', 'hypothesis' => 'Hipotezy', 'gap' => 'Braki', 'contradiction' => 'Sprzeczności', 'followup' => 'Pytania uzupełniające'] as $key => $label)
        <div class="rounded-lg border border-bs-border p-3">
          <dt class="text-sm text-bs-muted">{{ $label }}</dt>
          <dd class="text-2xl font-semibold">{{ $summary['counts'][$key] ?? 0 }}</dd>
        </div>
      @endforeach
    </dl>
    @if (! empty($summary['categories']))
      <div class="overflow-x-auto">
        <table class="w-full min-w-[30rem] text-left text-sm">
          <caption class="sr-only">Synteza wg obszaru wiedzy</caption>
          <thead class="text-bs-muted"><tr><th scope="col" class="py-1 pr-4">Obszar</th><th scope="col" class="py-1 pr-4">Fakty</th><th scope="col" class="py-1 pr-4">Hipotezy</th><th scope="col" class="py-1 pr-4">Braki</th><th scope="col" class="py-1">Sprzeczności</th></tr></thead>
          <tbody>
            @foreach ($summary['categories'] as $cat => $c)
              <tr class="border-t border-bs-border">
                <th scope="row" class="py-1 pr-4 font-medium">{{ $catalog['categories'][$cat] ?? $cat }}</th>
                <td class="py-1 pr-4">{{ $c['fact'] ?? 0 }}</td><td class="py-1 pr-4">{{ $c['hypothesis'] ?? 0 }}</td><td class="py-1 pr-4">{{ $c['gap'] ?? 0 }}</td><td class="py-1">{{ $c['contradiction'] ?? 0 }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
    <ul class="mt-3 flex flex-col gap-1 text-sm text-bs-muted">
      @foreach ($summary['stats']['sessions'] ?? [] as $s)
        <li class="break-words">Sesja „{{ $s['title'] }}”: pytań {{ $s['questions'] }}, z odpowiedzią {{ $s['answered'] }}, bez odpowiedzi {{ $s['gaps'] }}@if ($s['figjam']), z importu FigJam {{ $s['figjam'] }}@endif.</li>
      @endforeach
      <li>Pominięto „nie dotyczy”: {{ $summary['stats']['not_applicable'] ?? 0 }} · bez zmian od poprzedniej akceptacji: {{ $summary['unchanged'] ?? 0 }} · czeka w innej syntezie: {{ $summary['pending_elsewhere'] ?? 0 }} · zastąpiono starszych propozycji: {{ $summary['superseded'] ?? 0 }}.</li>
      <li>FigJam: {{ ($summary['figjam']['answers'] ?? 0) > 0 ? 'odpowiedzi z importu pliku: ' . $summary['figjam']['answers'] : 'brak odpowiedzi z FigJam (synteza z Discovery w aplikacji)' }} · integracja live niezweryfikowana.</li>
    </ul>
  </section>

  @if ($canEdit)
    <x-bstorm.card title="Snapshot do strategii" class="mb-6">
      <p class="mb-3 text-sm text-bs-muted">Snapshot zawiera wyłącznie zatwierdzoną wiedzę projektu oraz przypiętą listę braków, pytań uzupełniających i sprzeczności. Odrzucone propozycje i rewizje nie trafiają do niego.@if ($pendingCount) <strong class="text-bs-warning">{{ $pendingCount }} propozycji czeka na przegląd — nie zostaną uwzględnione jako wiedza (nierozstrzygnięte sprzeczności będą widoczne jako ostrzeżenie).</strong>@endif</p>
      <form method="post" action="{{ $synthesisBase }}/snapshot" class="flex flex-wrap items-end gap-3">
        <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
        <input type="hidden" name="run" value="{{ $run['uuid'] }}">
        <div class="min-w-0 flex-1"><x-bstorm.field id="syn-snap-label" name="label" label="Nazwa snapshotu (opcjonalnie)" maxlength="190" /></div>
        <x-bstorm.button type="submit" variant="secondary">Utwórz snapshot do strategii</x-bstorm.button>
      </form>
    </x-bstorm.card>
  @endif

  <nav aria-label="Filtr propozycji" class="mb-4 flex flex-wrap items-center gap-2">
    <a href="{{ $filterUrl(['status' => $filters['status']]) }}" @if ($filters['rodzaj'] === '') aria-current="page" @endif class="inline-flex min-h-11 items-center rounded-lg border border-bs-border bg-bs-surface px-3 font-medium hover:border-bs-accent aria-[current=page]:border-bs-accent aria-[current=page]:bg-bs-accent-soft">Wszystkie</a>
    @foreach ($catalog['kinds'] as $key => $label)
      <a href="{{ $filterUrl(['rodzaj' => $key, 'status' => $filters['status']]) }}" @if ($filters['rodzaj'] === $key) aria-current="page" @endif class="inline-flex min-h-11 items-center rounded-lg border border-bs-border bg-bs-surface px-3 font-medium hover:border-bs-accent aria-[current=page]:border-bs-accent aria-[current=page]:bg-bs-accent-soft">{{ $label }} <span class="ml-1 text-bs-muted">{{ $counts['kind'][$key] ?? 0 }}</span></a>
    @endforeach
    <form method="get" action="{{ $runBase }}" class="flex max-w-full min-w-0 flex-wrap items-center gap-2">
      @if ($filters['rodzaj'])<input type="hidden" name="rodzaj" value="{{ $filters['rodzaj'] }}">@endif
      <label for="syn-status" class="sr-only">Status</label>
      <select id="syn-status" name="status" class="min-h-11 min-w-0 max-w-full rounded-lg border border-bs-border-strong bg-bs-surface px-3">
        <option value="">Każdy status</option>
        @foreach ($catalog['statuses'] as $key => $label)
          <option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $label }} ({{ $counts['status'][$key] ?? 0 }})</option>
        @endforeach
      </select>
      <x-bstorm.button type="submit" variant="secondary">Filtruj</x-bstorm.button>
    </form>
  </nav>

  @if (! $proposals)
    <x-bstorm.state type="empty" title="Brak propozycji">
      @if ($filters['rodzaj'] || $filters['status']) Żadna propozycja nie pasuje do filtru. @else Wszystkie odpowiedzi zostały już wcześniej zaakceptowane bez zmian albo czekają w innej syntezie — nic nowego do przeglądu. @endif
    </x-bstorm.state>
  @else
    @if ($canEdit)
      <form method="post" action="{{ $runBase }}{{ ($q = array_filter($filters)) ? '?' . http_build_query($q) : '' }}" id="syn-review">
    @else
      <div>
    @endif
      @if ($canEdit)
        <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
        {{-- Enter w polu tekstowym nie może zaakceptować pierwszej propozycji: domyślny przycisk jest wyłączony --}}
        <button type="submit" disabled hidden aria-hidden="true" tabindex="-1"></button>
      @endif

      <ol class="flex flex-col gap-4">
        @foreach ($proposals as $p)
          @php
            $open = in_array($p['status'], ['pending', 'conflict'], true);
            $hasError = ($formErrors['proposal'] ?? '') === $p['uuid'];
          @endphp
          <li id="p-{{ $p['uuid'] }}" tabindex="-1">
            <article @class(['min-w-0 rounded-xl border bg-bs-surface p-5', 'border-bs-danger' => $hasError, 'border-bs-warning' => ! $hasError && $p['kind'] === 'contradiction', 'border-bs-border' => ! $hasError && $p['kind'] !== 'contradiction']) aria-labelledby="pt-{{ $p['uuid'] }}">
              <div class="mb-3 flex flex-wrap items-center gap-2">
                @if ($canEdit && $open)
                  <label class="inline-flex min-h-11 min-w-11 items-center gap-2">
                    <input type="checkbox" name="selected[]" value="{{ $p['uuid'] }}" aria-describedby="pt-{{ $p['uuid'] }}">
                    <span class="sr-only">Zaznacz do decyzji zbiorczej</span>
                  </label>
                  <input type="hidden" name="versions[{{ $p['uuid'] }}]" value="{{ $p['version'] }}">
                @endif
                <span class="font-mono text-sm text-bs-muted">#{{ $p['position'] }}</span>
                <x-bstorm.status :status="$kindTone[$p['kind']]" :label="$catalog['kinds'][$p['kind']]" />
                @if ($p['kind'] !== 'followup')
                  <x-bstorm.status :status="$typeTone[$p['type']] ?? 'review'" :label="'Typ: ' . ($catalog['types'][$p['type']] ?? $p['type'])" />
                @endif
                <x-bstorm.status :status="$p['status']" :label="$catalog['statuses'][$p['status']] ?? $p['status']" />
                <span class="text-sm text-bs-muted">{{ $catalog['categories'][$p['category']] ?? $p['category'] }}</span>
                @if ($p['edited'])<span class="text-sm text-bs-info">✎ edytowana (v{{ $p['version'] }})</span>@endif
              </div>

              <h3 id="pt-{{ $p['uuid'] }}" class="break-words font-semibold">{{ $p['title'] }}</h3>
              <div class="mt-2 whitespace-pre-line break-words">{{ $p['body'] }}</div>

              @if ($p['flags_data'])
                <ul class="mt-3 flex flex-col gap-1 text-sm text-bs-warning">
                  @foreach ($p['flags_data'] as $flag)
                    <li><span aria-hidden="true">⚠</span> {{ $catalog['flags'][$flag] ?? $flag }}</li>
                  @endforeach
                </ul>
              @endif

              <div class="mt-4">
                <p class="text-sm font-medium">Pochodzenie</p>
                <ul class="mt-1 flex flex-col gap-2">
                  @foreach ($p['provenance'] as $ref)
                    <li class="min-w-0 rounded-lg border border-bs-border p-3 text-sm">
                      <p class="break-words">
                        @if ($ref['session'])
                          <a href="{{ $projectBase }}/discovery/{{ $ref['session'] }}/warsztat" class="text-bs-link underline underline-offset-2">{{ $ref['label'] }}</a>
                        @else
                          {{ $ref['label'] }}
                        @endif
                      </p>
                      @if ($ref['excerpt'] !== '')
                        <blockquote class="mt-1 border-l-4 border-bs-border pl-3 whitespace-pre-line break-words text-bs-muted">{{ $ref['excerpt'] }}</blockquote>
                      @endif
                    </li>
                  @endforeach
                </ul>
              </div>

              @if ($p['target'])
                <div class="mt-4 rounded-lg border border-bs-border p-3 text-sm">
                  <p>Aktualizacja wpisu <a href="{{ $projectBase }}/wiedza/{{ $p['target']['uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $p['target']['title'] }}</a>
                    — rewizja bazowa {{ $p['base']['revision_no'] ?? '?' }}, bieżąca {{ $p['target']['revision_no'] }}.</p>
                  @if ($p['status'] === 'conflict' || ($p['base'] && (int) $p['base']['id'] !== (int) $p['target']['current_revision_id']))
                    <p class="mt-2 font-medium text-bs-warning"><span aria-hidden="true">⚠</span> Wpis zmienił się od syntezy. Bieżąca treść:</p>
                    <blockquote class="mt-1 border-l-4 border-bs-warning pl-3 whitespace-pre-line break-words">{{ $p['target']['body'] }}</blockquote>
                  @endif
                </div>
              @endif

              @if ($p['edited'] && $p['original_data'])
                <details class="mt-3 text-sm">
                  <summary class="inline-flex min-h-11 cursor-pointer items-center font-medium text-bs-link">Pokaż oryginalną propozycję</summary>
                  <p class="font-medium break-words">{{ $p['original_data']['title'] ?? '' }}</p>
                  <p class="whitespace-pre-line break-words text-bs-muted">{{ $p['original_data']['body'] ?? '' }}</p>
                </details>
              @endif

              @if ($p['status'] === 'accepted')
                <p class="mt-3 text-sm text-bs-success">
                  <span aria-hidden="true">✓</span> {{ $p['decider'] }}, {{ get_date_from_gmt($p['decided_at'], 'Y-m-d H:i') }}.
                  @if ($p['result_uuid']) <a href="{{ $projectBase }}/wiedza/{{ $p['result_uuid'] }}" class="underline underline-offset-2">Wpis wiedzy</a>@if (! $p['result_approved']) <span class="text-bs-warning">— rewizja czeka na zatwierdzenie: {{ $p['decision_note'] }}</span>@endif @else Pytanie trafi na listę braków snapshotu do strategii. @endif
                </p>
              @elseif ($p['status'] === 'rejected')
                <p class="mt-3 text-sm text-bs-muted">Odrzucona: {{ $p['decider'] }}, {{ get_date_from_gmt($p['decided_at'], 'Y-m-d H:i') }}@if ($p['decision_note']) — „{{ $p['decision_note'] }}”@endif.</p>
              @endif

              @if ($canEdit && $open)
                <div class="mt-4 flex flex-col gap-3">
                  <details>
                    <summary class="inline-flex min-h-11 cursor-pointer items-center text-sm font-medium text-bs-link">Uzasadnienie odrzucenia{{ $p['kind'] === 'contradiction' ? ' (wymagane)' : ' (opcjonalnie)' }}</summary>
                    <x-bstorm.field id="note-{{ $p['uuid'] }}" name="notes[{{ $p['uuid'] }}]" label="Uzasadnienie" type="textarea" rows="2" maxlength="500" />
                  </details>
                  <div class="flex flex-wrap gap-2">
                    @if ($p['status'] === 'conflict')
                      <x-bstorm.button type="submit" name="single" value="rebase:{{ $p['uuid'] }}">Odśwież względem bieżącej rewizji</x-bstorm.button>
                    @else
                      <x-bstorm.button type="submit" name="single" value="accept:{{ $p['uuid'] }}">{{ $p['kind'] === 'followup' ? 'Dodaj do listy braków' : 'Akceptuj' }}</x-bstorm.button>
                    @endif
                    <x-bstorm.button :href="$runBase . '/' . $p['uuid']" variant="secondary">Edytuj</x-bstorm.button>
                    <x-bstorm.button type="submit" name="single" value="reject:{{ $p['uuid'] }}" variant="secondary">Odrzuć</x-bstorm.button>
                  </div>
                </div>
              @endif
            </article>
          </li>
        @endforeach
      </ol>

      @if ($canEdit && collect($proposals)->contains(fn ($p) => in_array($p['status'], ['pending', 'conflict'], true)))
        <div class="mt-6 flex flex-wrap md:sticky md:bottom-0 items-end gap-3 bs-glass rounded-bs-card p-4">
          <div class="min-w-0 flex-1"><x-bstorm.field id="syn-batch-note" name="note" label="Uzasadnienie dla zbiorczego odrzucenia (opcjonalnie)" maxlength="500" /></div>
          <x-bstorm.button type="submit" name="action_type" value="batch_accept">Akceptuj zaznaczone</x-bstorm.button>
          <x-bstorm.button type="submit" name="action_type" value="batch_reject" variant="secondary">Odrzuć zaznaczone</x-bstorm.button>
        </div>
      @endif
    @if ($canEdit)
      </form>
    @else
      </div>
    @endif
  @endif
@endsection
