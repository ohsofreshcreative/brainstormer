@extends('brainstormer.layouts.app')

@section('title', $session['title'] . ' · Discovery · ' . $project['name'])

@php
  $sessionBase = $projectBase . '/discovery/' . $session['uuid'];
  $categories = \App\Brainstormer\Knowledge\Catalog::CATEGORIES;
  $origins = \App\Brainstormer\Discovery\Catalog::ORIGINS;
  $groups = [];
  foreach ($sections as $section) {
    $groups[] = ['section' => $section, 'questions' => array_values(array_filter($questions, fn ($q) => (int) $q['section_id'] === (int) $section['id']))];
  }
  $groups[] = ['section' => null, 'questions' => array_values(array_filter($questions, fn ($q) => $q['section_id'] === null))];
  $selectedCount = count(array_filter($questions, fn ($q) => (int) $q['selected'] === 1));
  $snapshotOptions = ['' => '— bez snapshotu (brief i materiały z zgodą AI) —'] + collect($snapshots)->mapWithKeys(fn ($s) => [$s['uuid'] => $s['label'] . ' · wpisów: ' . $s['item_count']])->all();
  $smallBtn = 'inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-bs-border-strong bg-bs-surface px-2 text-sm font-medium hover:border-bs-accent disabled:cursor-not-allowed disabled:opacity-50';
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.discovery.partials.session-nav', ['sessionTab' => 'przygotowanie'])

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <div class="flex min-w-0 flex-col gap-6">
      <x-bstorm.card title="Cel, zakres i agenda">
        <dl class="grid gap-x-4 gap-y-1 sm:grid-cols-[auto_minmax(0,1fr)] sm:gap-y-3">
          <dt class="font-medium">Cel warsztatu</dt><dd class="whitespace-pre-line break-words text-bs-muted">{{ $session['goal'] ?: '— nie określono' }}</dd>
          <dt class="font-medium">Zakres</dt><dd class="whitespace-pre-line break-words text-bs-muted">{{ $session['scope'] ?: '— nie określono' }}</dd>
          <dt class="font-medium">Agenda</dt><dd class="whitespace-pre-line break-words text-bs-muted">{{ $session['agenda'] ?: '— nie określono' }}</dd>
        </dl>
        @if ($canEdit)
          <div class="mt-4 flex flex-wrap gap-3">
            <x-bstorm.button variant="secondary" :href="$sessionBase . '/edycja'">Edytuj dane sesji</x-bstorm.button>
            <x-bstorm.button variant="secondary" :href="$sessionBase . '/duplikuj'">Duplikuj sesję</x-bstorm.button>
          </div>
        @endif
      </x-bstorm.card>

      <section aria-labelledby="questions-heading" class="min-w-0">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
          <h2 id="questions-heading" class="text-lg font-semibold">Pytania ({{ count($questions) }}, w zestawie {{ $selectedCount }})</h2>
          @if ($canEdit)
            <x-bstorm.button :href="$sessionBase . '/pytania/nowe'">Dodaj pytanie</x-bstorm.button>
          @endif
        </div>

        @if (! $questions && ! $sections)
          <x-bstorm.state type="empty" title="Sesja nie ma jeszcze pytań">Dodaj pytanie ręcznie, skorzystaj z sugestii braków albo zleć propozycje AI (panel obok).</x-bstorm.state>
        @endif

        <div class="flex flex-col gap-6">
          @foreach ($groups as $gi => $group)
            @php $section = $group['section']; @endphp
            @continue(! $section && ! $group['questions'])
            <div class="min-w-0 bs-glass rounded-bs-card p-4" @if ($section) id="s-{{ $section['uuid'] }}" @endif>
              <div class="mb-3 flex flex-wrap items-start justify-between gap-2">
                <h3 class="min-w-0 break-words font-semibold">{{ $section ? $section['title'] : 'Bez sekcji' }} <span class="font-normal text-bs-muted">({{ count($group['questions']) }})</span></h3>
                @if ($section && $canEdit)
                  <div class="flex flex-wrap gap-2">
                    <form method="post">@include('brainstormer.discovery.partials.set-fields')<input type="hidden" name="do" value="section_up"><input type="hidden" name="section" value="{{ $section['uuid'] }}">
                      <button type="submit" class="{{ $smallBtn }}" @disabled($gi === 0) aria-label="Przesuń sekcję „{{ $section['title'] }}” wyżej">↑</button></form>
                    <form method="post">@include('brainstormer.discovery.partials.set-fields')<input type="hidden" name="do" value="section_down"><input type="hidden" name="section" value="{{ $section['uuid'] }}">
                      <button type="submit" class="{{ $smallBtn }}" @disabled($gi === count($sections) - 1) aria-label="Przesuń sekcję „{{ $section['title'] }}” niżej">↓</button></form>
                  </div>
                @endif
              </div>

              @if ($group['questions'])
                <ol class="flex flex-col divide-y divide-bs-border">
                  @foreach ($group['questions'] as $qi => $q)
                    <li id="q-{{ $q['uuid'] }}" class="flex min-w-0 flex-col gap-2 py-3 sm:flex-row sm:items-start sm:justify-between">
                      <div class="min-w-0">
                        <p class="break-words">
                          <span class="text-bs-muted">{{ $qi + 1 }}.</span>
                          <a href="{{ $sessionBase }}/pytania/{{ $q['uuid'] }}" class="font-medium text-bs-link underline underline-offset-2">{{ $q['text'] }}</a>
                        </p>
                        <p class="mt-1 flex flex-wrap items-center gap-2 text-sm text-bs-muted">
                          <span>{{ $categories[$q['category']] ?? $q['category'] }}</span>
                          <span>· v{{ $q['version'] }}</span>
                          <span>· {{ $origins[$q['origin']] ?? $q['origin'] }}</span>
                          <x-bstorm.status :status="$q['answer_state']" />
                          @if (! (int) $q['selected'])<span class="rounded-full border border-bs-border-strong px-2 py-0.5">poza zestawem</span>@endif
                        </p>
                      </div>
                      @if ($canEdit)
                        <div class="flex shrink-0 flex-wrap gap-2">
                          <form method="post">@include('brainstormer.discovery.partials.set-fields')<input type="hidden" name="question" value="{{ $q['uuid'] }}"><input type="hidden" name="do" value="up">
                            <button type="submit" class="{{ $smallBtn }}" @disabled($qi === 0) aria-label="Przesuń wyżej: {{ \Illuminate\Support\Str::limit($q['text'], 60) }}">↑</button></form>
                          <form method="post">@include('brainstormer.discovery.partials.set-fields')<input type="hidden" name="question" value="{{ $q['uuid'] }}"><input type="hidden" name="do" value="down">
                            <button type="submit" class="{{ $smallBtn }}" @disabled($qi === count($group['questions']) - 1) aria-label="Przesuń niżej: {{ \Illuminate\Support\Str::limit($q['text'], 60) }}">↓</button></form>
                          <form method="post">@include('brainstormer.discovery.partials.set-fields')<input type="hidden" name="question" value="{{ $q['uuid'] }}"><input type="hidden" name="do" value="{{ (int) $q['selected'] ? 'unselect' : 'select' }}">
                            <button type="submit" class="{{ $smallBtn }} aria-pressed:border-bs-accent aria-pressed:bg-bs-accent-soft" aria-pressed="{{ (int) $q['selected'] ? 'true' : 'false' }}"><span aria-hidden="true" class="mr-1">{{ (int) $q['selected'] ? '✓' : '○' }}</span>W zestawie<span class="sr-only">: {{ \Illuminate\Support\Str::limit($q['text'], 60) }}</span></button></form>
                        </div>
                      @endif
                    </li>
                  @endforeach
                </ol>
              @else
                <p class="text-sm text-bs-muted">Brak pytań w tej sekcji.</p>
              @endif

              @if ($section && $canEdit)
                <details class="mt-3 border-t border-bs-border pt-3">
                  <summary class="inline-flex min-h-11 cursor-pointer items-center text-sm font-medium text-bs-link">Zmień nazwę lub usuń sekcję</summary>
                  <div class="mt-3 flex flex-col gap-3">
                    <form method="post" class="flex flex-wrap items-end gap-3">
                      @include('brainstormer.discovery.partials.set-fields')
                      <input type="hidden" name="do" value="section_rename"><input type="hidden" name="section" value="{{ $section['uuid'] }}">
                      <div class="min-w-0 flex-1"><x-bstorm.field id="section-title-{{ $section['uuid'] }}" name="section_title" label="Nazwa sekcji" maxlength="190" :value="$section['title']" /></div>
                      <x-bstorm.button type="submit" variant="secondary">Zapisz nazwę</x-bstorm.button>
                    </form>
                    <form method="post">
                      @include('brainstormer.discovery.partials.set-fields')
                      <input type="hidden" name="do" value="section_delete"><input type="hidden" name="section" value="{{ $section['uuid'] }}">
                      <x-bstorm.button type="submit" variant="secondary">Usuń sekcję (pytania przejdą do „Bez sekcji”)</x-bstorm.button>
                    </form>
                  </div>
                </details>
              @endif
            </div>
          @endforeach
        </div>

        @if ($canEdit)
          <form method="post" class="mt-4 flex flex-wrap items-end gap-3 rounded-xl border border-dashed border-bs-border-strong p-4">
            @include('brainstormer.discovery.partials.set-fields')
            <input type="hidden" name="do" value="section_add">
            <div class="min-w-0 flex-1"><x-bstorm.field id="new-section-title" name="section_title" label="Nowa sekcja" maxlength="190" :error="$formErrors['section_title'] ?? null" hint="Np. „Cele biznesowe”, „Klienci”." /></div>
            <x-bstorm.button type="submit" variant="secondary">Dodaj sekcję</x-bstorm.button>
          </form>
        @endif

        @if ($deleted)
          <details class="mt-4 bs-glass rounded-bs-card p-4">
            <summary class="inline-flex min-h-11 cursor-pointer items-center font-medium">Usunięte pytania ({{ count($deleted) }})</summary>
            <ul class="mt-3 flex flex-col divide-y divide-bs-border">
              @foreach ($deleted as $q)
                <li class="flex min-w-0 flex-wrap items-center justify-between gap-2 py-2">
                  <a href="{{ $sessionBase }}/pytania/{{ $q['uuid'] }}" class="min-w-0 break-words text-bs-link underline underline-offset-2">{{ $q['text'] }}</a>
                  @if ($canEdit)
                    <form method="post">@include('brainstormer.discovery.partials.set-fields')<input type="hidden" name="question" value="{{ $q['uuid'] }}"><input type="hidden" name="do" value="restore">
                      <x-bstorm.button type="submit" variant="secondary" size="sm">Przywróć</x-bstorm.button></form>
                  @endif
                </li>
              @endforeach
            </ul>
          </details>
        @endif
      </section>
    </div>

    <div class="flex min-w-0 flex-col gap-6">
      <x-bstorm.card title="Zestaw pytań">
        @if ($session['set_approved'])
          <p class="text-sm">Zatwierdzono wersję {{ $session['approved_set_version'] }} ({{ $selectedCount }} pytań w zestawie). Zmiana pytań, kolejności lub wyboru wróci sesję do szkicu.</p>
        @else
          <p class="text-sm text-bs-muted">Zatwierdzasz pytania oznaczone „W zestawie” ({{ $selectedCount }}) w wersji zestawu {{ $session['set_version'] }}. Zatwierdzony zestaw jest podstawą warsztatu i eksportu.</p>
        @endif
        @if ($canEdit)
          <div class="mt-4 flex flex-wrap gap-3">
            @if (! $session['set_approved'])
              <form method="post">@include('brainstormer.discovery.partials.set-fields')<input type="hidden" name="do" value="approve">
                <x-bstorm.button type="submit">Zatwierdź zestaw</x-bstorm.button></form>
            @elseif ($session['status'] === 'approved')
              <form method="post">@include('brainstormer.discovery.partials.set-fields')<input type="hidden" name="do" value="complete">
                <x-bstorm.button type="submit" variant="secondary">Oznacz warsztat jako zakończony</x-bstorm.button></form>
            @else
              <form method="post">@include('brainstormer.discovery.partials.set-fields')<input type="hidden" name="do" value="reopen">
                <x-bstorm.button type="submit" variant="secondary">Wznów warsztat</x-bstorm.button></form>
            @endif
            <x-bstorm.button variant="secondary" :href="$sessionBase . '/warsztat'">Przejdź do warsztatu</x-bstorm.button>
          </div>
        @endif
        <p class="mt-3 text-sm text-bs-muted">Eksporty: {{ count($exports) }}. <a href="{{ $sessionBase }}/eksport" class="text-bs-link underline underline-offset-2">Przygotuj lub pobierz eksport</a></p>
      </x-bstorm.card>

      <x-bstorm.card title="Braki i sugestie">
        <p class="mb-3 text-sm text-bs-muted">Informacyjnie — odpowiedzi nie są wymagane. Pytania w zestawie: bez odpowiedzi {{ $gaps['unanswered'] }}, „nie wiadomo” {{ $gaps['unknown'] }}, „nie dotyczy” {{ $gaps['not_applicable'] }}.</p>
        <ul class="mb-4 flex flex-col gap-1 text-sm">
          @foreach ($gaps['areas'] as $key => $area)
            <li class="flex flex-wrap justify-between gap-2">
              <span class="min-w-0 break-words">{{ $area['missing'] ? '⚠ ' : '' }}{{ $area['label'] }}</span>
              <span class="text-bs-muted">wiedza {{ $area['knowledge'] }} · pytania {{ $area['questions'] }} · odp. {{ $area['answered'] }}</span>
            </li>
          @endforeach
        </ul>
        @if ($gaps['suggestions'])
          <h3 class="mb-2 font-semibold">Sugerowane pytania uzupełniające</h3>
          <ul class="flex flex-col gap-3">
            @foreach ($gaps['suggestions'] as $key => $s)
              <li class="min-w-0 rounded-lg border border-bs-border p-3">
                <p class="break-words">{{ $s['text'] }}</p>
                <p class="mt-1 text-sm text-bs-muted">{{ $categories[$s['category']] ?? $s['category'] }} · {{ $s['reason'] }}</p>
                @if ($canEdit)
                  <form method="post" class="mt-2">@include('brainstormer.discovery.partials.set-fields')<input type="hidden" name="do" value="suggest"><input type="hidden" name="key" value="{{ $key }}">
                    <x-bstorm.button type="submit" variant="secondary" size="sm">Dodaj do sesji<span class="sr-only">: {{ \Illuminate\Support\Str::limit($s['text'], 60) }}</span></x-bstorm.button></form>
                @endif
              </li>
            @endforeach
          </ul>
        @else
          <p class="text-sm text-bs-muted">Brak sugestii — każdy obszar ma wiedzę lub pytania.</p>
        @endif
      </x-bstorm.card>

      <x-bstorm.card title="Pytania z AI">
        @if (! empty($formErrors['ai']))
          <x-bstorm.state type="error" title="Nie zlecono generowania" class="mb-4" live>{{ $formErrors['ai'] }}</x-bstorm.state>
        @endif
        @if ($ai['state'] === 'fixture')
          <p class="mb-3"><x-bstorm.status status="fixture" /></p>
        @endif
        @if ($proposals)
          <p class="mb-2 text-sm font-medium">Propozycje czekające na decyzję ({{ count($proposals) }}):</p>
          <ul class="mb-4 flex flex-col gap-2 text-sm">
            @foreach ($proposals as $p)
              <li class="break-words"><a href="{{ $projectBase }}/ai/propozycje/{{ $p['uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $p['payload_data']['text'] ?? 'Propozycja' }}</a> <span class="text-bs-muted">({{ strtoupper($p['mode']) }})</span></li>
            @endforeach
          </ul>
        @endif
        @if (! $canEdit)
          <p class="text-sm text-bs-muted">Zlecanie wymaga roli edytora.</p>
        @elseif (in_array($ai['state'], ['fixture', 'live'], true))
          <form method="post" action="{{ $sessionBase }}/ai" class="flex flex-col gap-4">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="request_token" value="{{ $requestToken }}">
            <x-bstorm.field id="ai-snapshot" name="snapshot" label="Snapshot zatwierdzonej wiedzy" type="select" :options="$snapshotOptions" hint="AI widzi brief, wybrany snapshot i materiały z jawną zgodą na AI. Wynik to propozycje — trafią do sesji dopiero po Twojej akceptacji." />
            <div><x-bstorm.button type="submit" variant="secondary">Zaproponuj pytania (AI)</x-bstorm.button></div>
          </form>
        @else
          <x-bstorm.button unavailable="Generowanie AI jest niedostępne ({{ $ai['state'] === 'off' ? 'wyłączone' : 'nieskonfigurowane' }}). Pytania możesz dodać ręcznie lub z sugestii.">Zaproponuj pytania (AI)</x-bstorm.button>
        @endif
      </x-bstorm.card>

      @if ($canEdit)
        <x-bstorm.card title="Usuń sesję">
          <form method="post" class="flex flex-col gap-3">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="do" value="delete_session">
            <p class="text-sm text-bs-muted">Sesja zniknie z listy; odpowiedzi i eksporty pozostaną w bazie na potrzeby audytu.</p>
            <label class="flex min-h-11 items-center gap-2"><input type="checkbox" name="confirm" value="1" class="size-5"> Potwierdzam usunięcie sesji „{{ $session['title'] }}”</label>
            <div><x-bstorm.button type="submit" variant="secondary">Usuń sesję</x-bstorm.button></div>
          </form>
        </x-bstorm.card>
      @endif
    </div>
  </div>
@endsection
