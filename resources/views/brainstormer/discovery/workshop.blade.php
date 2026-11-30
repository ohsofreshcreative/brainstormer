@extends('brainstormer.layouts.app')

@section('title', 'Warsztat · ' . $session['title'])

@php
  $sessionBase = $projectBase . '/discovery/' . $session['uuid'];
  $categories = \App\Brainstormer\Knowledge\Catalog::CATEGORIES;
  $dc = \App\Brainstormer\Discovery\Catalog::class;
  $byId = collect($sections)->keyBy('id');
  $grouped = collect($questions)->groupBy(fn ($q) => $q['section_id'] ?? 0);
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.discovery.partials.session-nav', ['sessionTab' => 'warsztat'])

  @if (! $session['set_approved'])
    <x-bstorm.state type="partial" title="Zestaw pytań nie jest zatwierdzony" class="mb-6">
      Odpowiedzi możesz zapisywać, ale eksport wymaga zatwierdzonego zestawu. <a href="{{ $sessionBase }}" class="font-medium text-bs-link underline underline-offset-2">Przejdź do przygotowania</a>
    </x-bstorm.state>
  @endif

  <dl class="mb-6 flex flex-wrap gap-3" aria-label="Stan odpowiedzi w zestawie">
    @foreach (['empty' => $gaps['unanswered'], 'answered' => count(array_filter($questions, fn ($q) => $q['answer_state'] === 'answered')), 'unknown' => $gaps['unknown'], 'not_applicable' => $gaps['not_applicable']] as $state => $n)
      <div class="rounded-lg border border-bs-border bg-bs-surface px-4 py-2">
        <dt class="text-sm text-bs-muted">{{ $dc::ANSWER_STATES[$state] }}</dt>
        <dd class="text-lg font-semibold">{{ $n }}</dd>
      </div>
    @endforeach
  </dl>

  @if (! $questions)
    <x-bstorm.state type="empty" title="Brak pytań w zestawie">Dodaj pytania i oznacz je „W zestawie” w <a href="{{ $sessionBase }}" class="text-bs-link underline underline-offset-2">przygotowaniu</a>.</x-bstorm.state>
  @endif

  <div class="flex flex-col gap-8">
    @foreach ($grouped as $sectionId => $items)
      <section class="min-w-0" aria-labelledby="ws-{{ $sectionId }}">
        <h3 id="ws-{{ $sectionId }}" class="mb-3 break-words text-lg font-semibold">{{ $sectionId ? $byId[$sectionId]['title'] : 'Bez sekcji' }}</h3>
        <ol class="flex flex-col gap-4">
          @foreach ($items as $i => $q)
            @php
              $isTarget = $target === $q['uuid'];
              $v = fn ($field, $default) => $isTarget && array_key_exists($field, $old) ? $old[$field] : $default;
              $state = $v('state', $q['answer_state']);
              $fid = 'a-' . substr($q['uuid'], 0, 8);
            @endphp
            <li id="q-{{ $q['uuid'] }}" class="min-w-0 rounded-xl border bg-bs-surface p-4 {{ $isTarget && $formErrors ? 'border-bs-danger' : 'border-bs-border' }}">
              <div class="flex flex-wrap items-start justify-between gap-2">
                <p class="min-w-0 break-words font-semibold"><span class="text-bs-muted">{{ $i + 1 }}.</span> {{ $q['text'] }}</p>
                <x-bstorm.status :status="$q['answer_state']" />
              </div>
              <p class="mt-1 text-sm text-bs-muted">{{ $categories[$q['category']] ?? $q['category'] }} · pytanie v{{ $q['version'] }}@if ($q['answer_version']) · odpowiedź v{{ $q['answer_version'] }} ({{ $q['answer_author'] }}, {{ get_date_from_gmt($q['answer_at'], 'Y-m-d H:i') }}, {{ $dc::label($dc::ANSWER_SOURCES, $q['answer_source']) }})@endif</p>
              @if ($q['help'])<p class="mt-1 whitespace-pre-line break-words text-sm text-bs-muted">Notatka: {{ $q['help'] }}</p>@endif

              @if ($isTarget && $conflict)
                <x-bstorm.state type="stale" title="Konflikt: aktualna odpowiedź v{{ $conflict['version_no'] }} ({{ $conflict['author'] }})" class="mt-3" live>
                  <span class="block">{{ $dc::label($dc::ANSWER_STATES, $conflict['state']) }}@if ($conflict['text']): {{ $conflict['text'] }}@endif</span>
                  <span class="mt-1 block">Twoja wersja nie została zapisana — jest w formularzu. Zapis utworzy wersję {{ $conflict['version_no'] + 1 }}.</span>
                </x-bstorm.state>
              @elseif ($isTarget && ! empty($formErrors['answer']))
                <x-bstorm.state type="error" title="Nie zapisano" class="mt-3" live>{{ $formErrors['answer'] }}</x-bstorm.state>
              @endif

              @if ($q['answer_text'] && ! $canEdit)
                <p class="mt-3 whitespace-pre-line break-words">{{ $q['answer_text'] }}</p>
              @endif

              @if ($canEdit)
                <form method="post" action="{{ $sessionBase }}/warsztat#q-{{ $q['uuid'] }}" class="mt-3 flex flex-col gap-3" novalidate>
                  <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
                  <input type="hidden" name="question" value="{{ $q['uuid'] }}">
                  <input type="hidden" name="base_version" value="{{ $isTarget && $conflict ? $conflict['version_no'] : $q['answer_version'] }}">
                  <fieldset class="min-w-0">
                    <legend class="mb-1 font-medium">Stan odpowiedzi</legend>
                    <div class="flex flex-wrap gap-x-4 gap-y-1">
                      @foreach ($dc::ANSWER_STATES as $key => $label)
                        <label class="inline-flex min-h-11 items-center gap-2" title="{{ $dc::ANSWER_STATE_HINTS[$key] }}">
                          <input type="radio" name="state" value="{{ $key }}" class="size-5" @checked($state === $key)> {{ $label }}
                        </label>
                      @endforeach
                    </div>
                  </fieldset>
                  <x-bstorm.field :id="$fid . '-text'" name="text" label="Odpowiedź / uwagi" type="textarea" rows="3" :error="$isTarget ? ($formErrors['text'] ?? null) : null"
                    hint="„Odpowiedź” wymaga treści; przy „Nie wiadomo” i „Nie dotyczy” treść jest opcjonalna.">{{ $v('text', (string) $q['answer_text']) }}</x-bstorm.field>
                  <div class="grid gap-3 sm:grid-cols-2">
                    <x-bstorm.field :id="$fid . '-source'" name="source" label="Źródło" type="select" :options="array_intersect_key($dc::ANSWER_SOURCES, array_flip($dc::MANUAL_SOURCES))" :selected="$v('source', in_array($q['answer_source'], $dc::MANUAL_SOURCES, true) ? $q['answer_source'] : 'workshop')" :error="$isTarget ? ($formErrors['source'] ?? null) : null" />
                    <x-bstorm.field :id="$fid . '-note'" name="source_note" label="Kto / skąd (opcjonalnie)" maxlength="255" :value="$v('source_note', (string) $q['answer_source_note'])" />
                  </div>
                  <div class="flex flex-wrap items-center gap-3">
                    <x-bstorm.button type="submit" variant="secondary">Zapisz odpowiedź<span class="sr-only"> na pytanie {{ $i + 1 }}</span></x-bstorm.button>
                    <a href="{{ $sessionBase }}/pytania/{{ $q['uuid'] }}" class="inline-flex min-h-11 items-center text-sm text-bs-link underline underline-offset-2">Historia odpowiedzi</a>
                  </div>
                </form>
              @endif
            </li>
          @endforeach
        </ol>
      </section>
    @endforeach
  </div>
@endsection
