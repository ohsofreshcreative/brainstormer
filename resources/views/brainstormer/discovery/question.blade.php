@extends('brainstormer.layouts.app')

@section('title', ($question ? 'Pytanie' : 'Nowe pytanie') . ' · ' . $session['title'])

@php
  $sessionBase = $projectBase . '/discovery/' . $session['uuid'];
  $categories = \App\Brainstormer\Knowledge\Catalog::CATEGORIES;
  $dc = \App\Brainstormer\Discovery\Catalog::class;
  $value = fn ($field, $default = '') => array_key_exists($field, $old) ? $old[$field] : ($question ? (string) ($question[$field === 'section' ? 'section_uuid' : $field] ?? '') : $default);
  $sectionOptions = ['' => '— bez sekcji —'] + collect($sections)->pluck('title', 'uuid')->all();
  $deleted = $question && $question['status'] === 'deleted';
  $editable = $canEdit && ! $deleted;
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.discovery.partials.session-nav', ['sessionTab' => 'przygotowanie'])

  @if ($conflictCurrent)
    <x-bstorm.state type="stale" title="Konflikt zapisu" class="mb-6">Porównaj aktualną wersję z Twoją (w formularzu) i zapisz ponownie.</x-bstorm.state>
  @endif

  @if ($deleted)
    <x-bstorm.state type="unconfigured" title="Pytanie usunięte z zestawu" class="mb-6">Historia wersji i odpowiedzi pozostaje. Przywrócić je można na stronie sesji („Usunięte pytania”).</x-bstorm.state>
  @endif

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <div class="flex min-w-0 flex-col gap-6">
      @if ($conflictCurrent)
        <x-bstorm.card title="Aktualna wersja {{ $conflictCurrent['version'] }} (zapisana przez inną osobę)">
          <p class="whitespace-pre-line break-words">{{ $conflictCurrent['text'] }}</p>
          <p class="mt-2 text-sm text-bs-muted">{{ $categories[$conflictCurrent['category']] ?? '' }}@if ($conflictCurrent['help']) · {{ $conflictCurrent['help'] }}@endif</p>
          <p class="mt-3 text-sm text-bs-muted">Formularz zawiera Twoją niezapisaną wersję. Zapis utworzy kolejną wersję — poprzednie pozostaną w historii.</p>
        </x-bstorm.card>
      @endif

      @if ($editable)
        <x-bstorm.card :title="$question ? 'Edycja pytania (zapis = wersja ' . ($question['version'] + 1) . ')' : 'Nowe pytanie'">
          <form method="post" class="flex flex-col gap-4" novalidate>
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            @if ($question)
              <input type="hidden" name="lock_version" value="{{ $question['lock_version'] }}">
            @else
              <input type="hidden" name="set_version" value="{{ $session['set_version'] }}">
            @endif
            <x-bstorm.field id="q-text" name="text" label="Treść pytania (wymagana)" type="textarea" rows="3" required maxlength="1000" :error="$formErrors['text'] ?? null">{{ $value('text') }}</x-bstorm.field>
            <div class="grid gap-4 sm:grid-cols-2">
              <x-bstorm.field id="q-category" name="category" label="Obszar wiedzy" type="select" :options="['' => '— wybierz —'] + $categories" :selected="$value('category')" :error="$formErrors['category'] ?? null" hint="Odpowiedź zasili ten obszar wspólnej wiedzy." />
              <x-bstorm.field id="q-section" name="section" label="Sekcja" type="select" :options="$sectionOptions" :selected="$value('section')" :error="$formErrors['section'] ?? null" />
            </div>
            <x-bstorm.field id="q-help" name="help" label="Notatka dla prowadzącego (opcjonalnie)" type="textarea" rows="2" maxlength="1000" :error="$formErrors['help'] ?? null">{{ $value('help') }}</x-bstorm.field>
            @if ($question)
              <x-bstorm.field id="q-change-note" name="change_note" label="Opis zmiany (opcjonalnie)" maxlength="255" :value="$old['change_note'] ?? ''" />
            @endif
            <div class="flex flex-wrap gap-3">
              <x-bstorm.button type="submit">{{ $question ? 'Zapisz nową wersję' : 'Dodaj pytanie' }}</x-bstorm.button>
              <x-bstorm.button variant="secondary" :href="$sessionBase . ($question ? '#q-' . $question['uuid'] : '')">Anuluj</x-bstorm.button>
            </div>
          </form>
        </x-bstorm.card>
      @elseif ($question)
        <x-bstorm.card>
          <p class="text-sm text-bs-muted">{{ $categories[$question['category']] ?? $question['category'] }} · wersja {{ $question['version'] }}</p>
          <p class="mt-1 whitespace-pre-line break-words text-lg font-semibold">{{ $question['text'] }}</p>
          @if ($question['help'])<p class="mt-2 whitespace-pre-line break-words text-bs-muted">{{ $question['help'] }}</p>@endif
        </x-bstorm.card>
      @endif

      @if ($question)
        <x-bstorm.card title="Odpowiedzi (wersje)">
          @if ($answers)
            <ol class="flex flex-col gap-3">
              @foreach ($answers as $a)
                <li class="min-w-0 rounded-lg border border-bs-border p-3">
                  <p class="flex flex-wrap items-center gap-2 text-sm text-bs-muted">
                    <span class="font-medium text-bs-text">Wersja {{ $a['version_no'] }}</span>
                    <x-bstorm.status :status="$a['state']" />
                    <span class="min-w-0 break-all">{{ $a['author'] }}, {{ get_date_from_gmt($a['created_at'], 'Y-m-d H:i') }}</span>
                    <span>· źródło: {{ $dc::label($dc::ANSWER_SOURCES, $a['source']) }}</span>
                    <span>· dotyczy wersji pytania {{ $a['question_version'] }}</span>
                  </p>
                  @if ($a['text'])<p class="mt-2 whitespace-pre-line break-words">{{ $a['text'] }}</p>@endif
                  @if ($a['source_note'])<p class="mt-1 break-words text-sm text-bs-muted">{{ $a['source_note'] }}</p>@endif
                </li>
              @endforeach
            </ol>
          @else
            <x-bstorm.state type="empty" title="Brak odpowiedzi">Odpowiedzi zapisuje się w widoku <a href="{{ $sessionBase }}/warsztat" class="text-bs-link underline underline-offset-2">Warsztat</a>.</x-bstorm.state>
          @endif
        </x-bstorm.card>
      @endif
    </div>

    @if ($question)
      <div class="flex min-w-0 flex-col gap-6">
        <x-bstorm.card title="Identyfikacja">
          <dl class="grid gap-x-3 gap-y-1 text-sm sm:grid-cols-[auto_minmax(0,1fr)] sm:gap-y-2">
            <dt class="text-bs-muted">UUID</dt><dd class="break-all font-mono">{{ $question['uuid'] }}</dd>
            <dt class="text-bs-muted">Wersja</dt><dd>{{ $question['version'] }}</dd>
            <dt class="text-bs-muted">Pochodzenie</dt><dd class="break-words">{{ $dc::label($dc::ORIGINS, $question['origin']) }}@if ($question['proposal_uuid']) · <a href="{{ $projectBase }}/ai/propozycje/{{ $question['proposal_uuid'] }}" class="text-bs-link underline underline-offset-2">propozycja</a>@endif</dd>
            <dt class="text-bs-muted">W zestawie</dt><dd>{{ (int) $question['selected'] ? 'tak' : 'nie' }}</dd>
          </dl>
        </x-bstorm.card>

        <x-bstorm.card title="Historia wersji">
          <ol class="flex flex-col gap-3">
            @foreach ($versions as $v)
              <li class="min-w-0 border-b border-bs-border pb-3 last:border-0">
                <p class="break-words text-sm text-bs-muted"><span class="font-medium text-bs-text">v{{ $v['version_no'] }}</span> · {{ $v['author'] }}, {{ get_date_from_gmt($v['created_at'], 'Y-m-d H:i') }} · {{ $categories[$v['category']] ?? $v['category'] }}</p>
                <p class="mt-1 whitespace-pre-line break-words">{{ $v['text'] }}</p>
                @if ($v['change_note'])<p class="mt-1 break-words text-sm text-bs-muted">{{ $v['change_note'] }}</p>@endif
              </li>
            @endforeach
          </ol>
        </x-bstorm.card>

        @if ($editable)
          <x-bstorm.card title="Usuń pytanie">
            <form method="post" class="flex flex-col gap-3">
              @include('brainstormer.discovery.partials.set-fields')
              <input type="hidden" name="do" value="delete">
              <p class="text-sm text-bs-muted">Pytanie zniknie z zestawu; odpowiedzi i historia wersji zostaną zachowane.</p>
              <div><x-bstorm.button type="submit" variant="secondary">Usuń z sesji</x-bstorm.button></div>
            </form>
          </x-bstorm.card>
        @endif
      </div>
    @endif
  </div>
@endsection
