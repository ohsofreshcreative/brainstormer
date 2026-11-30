@extends('brainstormer.layouts.app')

@section('title', ($kind === 'concept' ? 'Warsztat koncepcyjny' : 'Discovery') . ' · ' . $project['name'])

{{-- Discovery w wersji prostej: sekcje → pytania z AI (edycja w miejscu) → eksport do FigJam --}}
@php
  $nonce = wp_create_nonce($nonceAction);
  $aiReady = in_array($ai['state'], ['live', 'fixture'], true);
  $aiHint = $aiReady ? null : ($ai['state'] === 'off' ? 'AI jest wyłączone — włącz je w Ustawieniach.' : 'Połącz AI w Ustawieniach → Integracja AI.');
  $generatingAll = in_array('', $activeRuns, true);
  $total = count($questions);
  $answered = count(array_filter($questions, fn ($q) => $q['answer_state'] !== 'empty'));
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  @if (! $session)
    <x-bstorm.state type="empty" title="Warsztat nie został jeszcze przygotowany">
      Discovery przygotowuje właściciel lub edytor projektu.
    </x-bstorm.state>
  @else
    <div data-bs-live="{{ $liveUrl }}" data-bs-chat="{{ $chatUrl }}" data-bs-answer="{{ $answerUrl }}" data-bs-notes="{{ $notesUrl }}" data-bs-nonce="{{ $nonce }}" data-bs-stamp="{{ $stamp }}"
      class="bs-glass mb-6 flex flex-wrap items-center justify-between gap-3 rounded-bs-card p-3">
      <div class="flex items-center gap-2" aria-live="polite">
        <span class="size-2 rounded-full bg-bs-accent"></span>
        <span class="text-sm text-bs-muted">Na warsztacie:</span>
        <span data-bs-people class="flex flex-wrap gap-1 text-sm"></span>
      </div>
    </div>

    <button type="button" data-bs-chat-toggle data-bs-chat-fab aria-expanded="false" aria-controls="bs-chat" aria-label="Czat zespołu"
      class="fixed bottom-6 right-6 z-40 inline-flex size-14 items-center justify-center rounded-full bg-bs-accent text-white shadow-lg transition hover:scale-105 focus-visible:outline-2 focus-visible:outline-offset-2">
      <x-bstorm.icon name="chat" size="26" />
      <span data-bs-unread class="absolute -right-1 -top-1 hidden min-w-6 rounded-full bg-bs-danger px-1.5 text-center text-xs font-semibold leading-6 text-white ring-2 ring-bs-surface"></span>
    </button>

    <aside id="bs-chat" hidden aria-label="Czat zespołu"
      class="bs-glass fixed bottom-24 right-6 z-40 flex h-[min(40rem,calc(100vh-8rem))] w-[min(26rem,calc(100vw-3rem))] flex-col overflow-hidden rounded-bs-card shadow-2xl">
      <header class="flex items-center justify-between gap-3 border-b border-bs-border px-4 py-3">
        <div class="flex items-center gap-3">
          <span class="inline-flex size-9 items-center justify-center rounded-full bg-bs-accent-soft text-bs-link"><x-bstorm.icon name="chat" size="18" /></span>
          <div>
            <h2 class="font-semibold leading-tight">Czat zespołu</h2>
            <p data-bs-chat-people class="text-xs text-bs-muted">Widzą to tylko członkowie projektu</p>
          </div>
        </div>
        <button type="button" data-bs-chat-toggle aria-label="Zamknij czat" class="inline-flex size-9 items-center justify-center rounded-full text-bs-muted hover:bg-bs-accent-soft hover:text-bs-text">✕</button>
      </header>
      <ol data-bs-messages class="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto px-4 py-4" aria-live="polite"></ol>
      <p data-bs-chat-empty class="px-4 pb-4 text-center text-sm text-bs-muted">Brak wiadomości — napisz pierwszą.</p>
      <form data-bs-chat-form class="flex items-end gap-2 border-t border-bs-border p-3">
        <label for="bs-chat-input" class="sr-only">Wiadomość</label>
        <textarea id="bs-chat-input" name="body" rows="1" maxlength="2000" placeholder="Napisz do zespołu…"
          class="max-h-32 min-h-11 min-w-0 flex-1 resize-none rounded-2xl border border-bs-border-strong bg-bs-surface px-4 py-2.5"></textarea>
        <button type="submit" aria-label="Wyślij" class="inline-flex size-11 shrink-0 items-center justify-center rounded-full bg-bs-accent text-white hover:opacity-90"><x-bstorm.icon name="send" size="20" /></button>
      </form>
    </aside>


    @if ($kind === 'concept')
      @include('brainstormer.discovery.partials.cases-modal', ['cases' => $cases])
    @endif

    <div data-bs-live-root>
    @if ($activeRuns)
      <div data-bs-autorefresh="5" aria-live="polite" class="bs-glass mb-6 flex items-center gap-3 rounded-bs-card p-4">
        <x-bstorm.icon name="sparkles" class="animate-pulse text-bs-link" />
        <span>AI przygotowuje pytania{{ $generatingAll ? ' do wszystkich sekcji' : '' }} na podstawie briefu i materiałów. Strona odświeży się sama.</span>
      </div>
    @elseif ($failedRun)
      <x-bstorm.state type="error" title="Nie udało się wygenerować pytań" class="mb-6">{{ $failedRun['error_message'] ?: 'Spróbuj ponownie.' }}</x-bstorm.state>
    @endif

    <p class="mb-4 text-sm text-bs-muted">
      AI układa pytania z: brief {{ $inputs['brief'] ? '✓' : '— brak' }} · notatki {{ $inputs['notes'] }} · pliki {{ $inputs['files'] }}.
      <a href="{{ $projectBase }}/materialy" class="font-medium text-bs-link hover:underline">Uzupełnij materiały</a>
    </p>

    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
      <p class="text-bs-muted">
        {{ count($sections) }} sekcji · {{ $total }} pytań
        @if ($answered) · odpowiedzi: {{ $answered }} @endif
      </p>

      @if ($canEdit)
        <div class="flex flex-wrap items-center gap-3">
          @if ($runMode)
            <span class="inline-flex min-h-11 items-center gap-2 rounded-full bg-bs-success-soft px-4 font-semibold text-bs-success"><span class="size-2 animate-pulse rounded-full bg-current"></span>Warsztat w toku</span>
            <form method="post">
              <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
              <input type="hidden" name="do" value="mode">
              <input type="hidden" name="mode" value="prep">
              <x-bstorm.button type="submit" variant="secondary">Wróć do przygotowania</x-bstorm.button>
            </form>
          @elseif ($aiReady)
            <form method="post">
              <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
              <input type="hidden" name="do" value="generate">
              <input type="hidden" name="request_token" value="{{ $requestToken }}">
              <x-bstorm.button type="submit" :disabled="$generatingAll"><x-bstorm.icon name="sparkles" />{{ $total ? 'Wygeneruj pytania do wszystkich sekcji' : 'Wygeneruj pytania' }}</x-bstorm.button>
            </form>
          @else
            <x-bstorm.button :unavailable="$aiHint"><x-bstorm.icon name="sparkles" />Wygeneruj pytania</x-bstorm.button>
          @endif

          @if (! $runMode)
            <form method="post">
              <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
              <input type="hidden" name="do" value="mode">
              <input type="hidden" name="mode" value="run">
              <x-bstorm.button type="submit" variant="secondary">Rozpocznij warsztat →</x-bstorm.button>
            </form>
          @endif

          @if ($kind === 'discovery')
            <x-bstorm.button variant="secondary" :href="$projectBase . '/discovery/podsumowanie'">Podsumowanie A4</x-bstorm.button>
          @endif

          @if ($total)
            <form method="post">
              <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
              <input type="hidden" name="do" value="figjam">
              <x-bstorm.button type="submit" variant="secondary"><x-bstorm.icon name="download" />Eksportuj do FigJam</x-bstorm.button>
            </form>
          @endif
        </div>
      @elseif ($total)
        <x-bstorm.button variant="secondary" :href="$figjamUrl">FigJam</x-bstorm.button>
      @endif
    </div>

    <div class="grid items-start gap-6 lg:grid-cols-3">
    <div class="flex min-w-0 flex-col gap-6 lg:col-span-2">
      @foreach ($sections as $i => $section)
        @php
          $items = array_values(array_filter($questions, fn ($q) => $q['section_uuid'] === $section['uuid']));
          $busy = $generatingAll || in_array($section['uuid'], $activeRuns, true);
        @endphp

        <section id="s-{{ $section['uuid'] }}" aria-labelledby="h-{{ $section['uuid'] }}" class="bs-glass min-w-0 rounded-bs-card p-5">
          <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
            <h2 id="h-{{ $section['uuid'] }}" class="flex min-w-0 items-baseline gap-3 break-words text-lg font-semibold">
              <span class="text-bs-muted">{{ $i + 1 }}.</span>{{ $section['title'] }}
              <span class="text-sm font-normal text-bs-muted">{{ count($items) }}</span>
            </h2>

            @if ($canEdit && ! $runMode)
              <div class="flex flex-wrap items-center gap-2">
                @if ($aiReady)
                  <form method="post">
                    <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
                    <input type="hidden" name="do" value="generate">
                    <input type="hidden" name="section" value="{{ $section['uuid'] }}">
                    <input type="hidden" name="request_token" value="{{ wp_generate_uuid4() }}">
                    <x-bstorm.button type="submit" variant="ghost" size="sm" :disabled="$busy">
                      <x-bstorm.icon name="sparkles" size="16" />{{ $busy ? 'Generuję…' : ($items ? 'Dogeneruj pytania' : 'Wygeneruj pytania') }}
                    </x-bstorm.button>
                  </form>
                @endif

                <details class="relative" data-bs-menu>
                  <summary aria-label="Opcje sekcji {{ $section['title'] }}" class="inline-flex min-h-9 min-w-9 cursor-pointer list-none items-center justify-center rounded-bs-control hover:bg-bs-accent-soft [&::-webkit-details-marker]:hidden">
                    <x-bstorm.icon name="more" />
                  </summary>
                  <div class="bs-glass absolute right-0 z-20 mt-2 flex w-72 flex-col gap-3 rounded-bs-control p-3">
                    <form method="post" class="flex flex-col gap-2">
                      <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
                      <input type="hidden" name="do" value="section_rename">
                      <input type="hidden" name="section" value="{{ $section['uuid'] }}">
                      <label for="rn-{{ $section['uuid'] }}" class="text-sm font-medium">Nazwa sekcji</label>
                      <input id="rn-{{ $section['uuid'] }}" name="text" value="{{ $section['title'] }}" maxlength="190" required class="min-h-11 w-full rounded-lg border border-bs-border-strong bg-bs-surface px-3">
                      <x-bstorm.button type="submit" variant="secondary" size="sm">Zmień nazwę</x-bstorm.button>
                    </form>
                    <form method="post" onsubmit="return confirm('Usunąć sekcję? Jej pytania trafią do „Bez sekcji”.')">
                      <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
                      <input type="hidden" name="do" value="section_delete">
                      <input type="hidden" name="section" value="{{ $section['uuid'] }}">
                      <button type="submit" class="min-h-9 text-sm text-bs-danger hover:underline">Usuń sekcję</button>
                    </form>
                  </div>
                </details>
              </div>
            @endif
          </div>

          @if ($items === [])
            <p class="text-bs-muted">{{ $busy ? 'Pytania pojawią się tu za chwilę…' : ($runMode ? 'Brak pytań — dopisz własne.' : 'Brak pytań — wygeneruj je z AI albo dopisz własne.') }}</p>
          @else
            <ol class="flex flex-col divide-y divide-bs-border">
              @foreach ($items as $n => $q)
                <li id="q-{{ $q['uuid'] }}" class="flex items-start gap-3 py-3">
                  <span class="min-w-6 pt-2.5 text-sm text-bs-muted">{{ $n + 1 }}.</span>
                  <div class="min-w-0 flex-1">
                    @if ($canEdit && ! $runMode)
                      <form method="post" class="flex items-start gap-2">
                        <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
                        <input type="hidden" name="do" value="question_save">
                        <input type="hidden" name="question" value="{{ $q['uuid'] }}">
                        <input type="hidden" name="lock_version" value="{{ $q['lock_version'] }}">
                        <label for="qt-{{ $q['uuid'] }}" class="sr-only">Pytanie {{ $n + 1 }}</label>
                        <textarea id="qt-{{ $q['uuid'] }}" data-bs-field="q-{{ $q['uuid'] }}" name="text" rows="1" maxlength="1000" required data-bs-autogrow
                          class="min-h-11 w-full resize-none rounded-lg border border-transparent bg-transparent px-3 py-2 hover:border-bs-border focus:border-bs-border-strong focus:bg-bs-surface">{{ $q['text'] }}</textarea>
                        <button type="submit" class="hidden min-h-11 shrink-0 rounded-lg px-3 text-sm font-medium text-bs-link hover:bg-bs-accent-soft" data-bs-save>Zapisz</button>
                      </form>
                    @else
                      <p class="whitespace-pre-line break-words px-3 py-2">{{ $q['text'] }}</p>
                    @endif

                    @php $guide = \App\Brainstormer\Discovery\Catalog::parseHelp((string) $q['help']); @endphp
                    @if ($guide)
                      <div class="mt-1 flex flex-col gap-2 px-3 text-sm">
                        @foreach ($guide as $label => $body)
                          @php $lines = array_values(array_filter(array_map('trim', explode("\n", $body)))); $isList = $lines && count(array_filter($lines, fn ($l) => str_starts_with($l, '- '))) >= count($lines) - 1; @endphp
                          <div class="{{ $label === 'Kontekst' ? 'rounded-xl bg-bs-workspace/60 p-3' : '' }}">
                            <p class="mb-0.5 text-xs font-semibold uppercase tracking-wider {{ $label === 'Dopytaj' ? 'text-bs-link' : 'text-bs-muted' }}">{{ $label }}</p>
                            @if ($isList)
                              <ul class="list-disc pl-5">
                                @foreach ($lines as $line)
                                  @if (str_starts_with($line, '- '))<li>{{ substr($line, 2) }}</li>@else<li class="list-none -ml-5 text-bs-muted">{{ $line }}</li>@endif
                                @endforeach
                              </ul>
                            @else
                              <p class="whitespace-pre-line">{{ $body }}</p>
                            @endif
                          </div>
                        @endforeach
                      </div>
                    @endif

                    @if ($canEdit)
                      @php
                        $qNotes = $answerNotes[(int) $q['id']] ?? [];
                        $mine = collect($qNotes)->firstWhere('user', $me);
                        $others = array_values(array_filter($qNotes, fn ($n) => $n['user'] !== $me));
                        $legacy = ! $qNotes && $q['answer_state'] === 'answered' ? $q['answer_text'] : null;
                      @endphp
                      <div class="mt-2 flex flex-col gap-2 pl-3">
                        @foreach ($others as $note)
                          <div class="rounded-xl border border-bs-border bg-bs-surface/60 px-3 py-2">
                            <p class="text-xs font-semibold text-bs-link">{{ $note['name'] }}</p>
                            <p class="whitespace-pre-line break-words text-sm">{{ $note['text'] }}</p>
                          </div>
                        @endforeach
                        @if ($legacy)
                          <div class="rounded-xl border border-bs-border bg-bs-surface/60 px-3 py-2">
                            <p class="text-xs font-semibold text-bs-muted">Zapisana odpowiedź</p>
                            <p class="whitespace-pre-line break-words text-sm">{{ $legacy }}</p>
                          </div>
                        @endif
                        <div class="rounded-xl border border-dashed border-bs-accent/50 bg-bs-accent-soft/40 px-3 py-2 transition focus-within:border-solid focus-within:border-bs-accent/70 focus-within:bg-bs-accent-soft/60">
                          <label for="a-{{ $q['uuid'] }}" class="flex items-center gap-1.5 text-xs font-semibold text-bs-link">
                            <x-bstorm.icon name="plus" size="14" />{{ $others || $legacy ? 'Twoja notatka do odpowiedzi' : 'Odpowiedź klienta' }}
                          </label>
                          <textarea id="a-{{ $q['uuid'] }}" rows="1" maxlength="20000" data-bs-autogrow data-bs-field="a-{{ $q['uuid'] }}"
                            data-bs-answer-for="{{ $q['uuid'] }}" placeholder="Kliknij i wpisz, co powiedział klient…"
                            class="block min-h-9 w-full resize-none border-0 bg-transparent p-0 pt-1 text-sm shadow-none focus:shadow-none">{{ $mine['text'] ?? '' }}</textarea>
                          <p data-bs-answer-status class="text-xs text-bs-muted" aria-live="polite"></p>
                        </div>
                      </div>
                    @elseif ($q['answer_state'] !== 'empty')
                      <p class="ml-3 mt-1 whitespace-pre-line break-words border-l-2 border-bs-accent pl-3 text-sm text-bs-muted">
                        {{ $q['answer_state'] === 'answered' ? $q['answer_text'] : \App\Brainstormer\Discovery\Catalog::ANSWER_STATES[$q['answer_state']] }}
                      </p>
                    @endif
                  </div>

                  @if ($canEdit && ! $runMode)
                    <form method="post">
                      <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
                      <input type="hidden" name="do" value="question_delete">
                      <input type="hidden" name="question" value="{{ $q['uuid'] }}">
                      <button type="submit" aria-label="Usuń pytanie {{ $n + 1 }}" title="Usuń pytanie"
                        class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg text-bs-muted hover:bg-bs-accent-soft hover:text-bs-danger">✕</button>
                    </form>
                  @endif
                </li>
              @endforeach
            </ol>
          @endif

          @if ($canEdit)
            <form method="post" class="mt-3 flex items-start gap-2">
              <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
              <input type="hidden" name="do" value="question_add">
              <input type="hidden" name="section" value="{{ $section['uuid'] }}">
              <label for="add-{{ $section['uuid'] }}" class="sr-only">Nowe pytanie w sekcji {{ $section['title'] }}</label>
              <input id="add-{{ $section['uuid'] }}" name="text" maxlength="1000" required placeholder="+ Dodaj własne pytanie"
                class="min-h-11 w-full rounded-lg border border-dashed border-bs-border-strong bg-transparent px-3 focus:border-solid focus:bg-bs-surface">
              <x-bstorm.button type="submit" variant="secondary">Dodaj</x-bstorm.button>
            </form>
          @endif
        </section>
      @endforeach

      @php $orphans = array_values(array_filter($questions, fn ($q) => $q['section_uuid'] === null)); @endphp
      @if ($orphans)
        <section class="bs-glass min-w-0 rounded-bs-card p-5">
          <h2 class="mb-3 text-lg font-semibold">Bez sekcji</h2>
          <ul class="list-disc pl-6">
            @foreach ($orphans as $q)
              <li class="break-words py-1">{{ $q['text'] }}</li>
            @endforeach
          </ul>
        </section>
      @endif

      @if ($canEdit && ! $runMode)
        <form method="post" class="flex flex-wrap items-end gap-3">
          <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
          <input type="hidden" name="do" value="section_add">
          <div class="min-w-0 flex-1 sm:max-w-md">
            <x-bstorm.field id="new-section" name="text" label="Nowa sekcja" maxlength="190" required placeholder="np. SEO i widoczność" />
          </div>
          <x-bstorm.button type="submit" variant="secondary"><x-bstorm.icon name="plus" />Dodaj sekcję</x-bstorm.button>
        </form>
      @endif
    </div>

    {{-- Wspólne notatki warsztatu (widoczne dla całego zespołu, na żywo) --}}
    <div class="flex min-w-0 flex-col gap-6 lg:sticky lg:top-6 lg:max-h-[calc(100vh-3rem)] lg:overflow-y-auto">
    <aside aria-labelledby="wn-heading" class="bs-glass flex min-w-0 flex-col rounded-bs-card p-5 {{ $kind === 'concept' ? 'lg:max-h-[55vh]' : 'lg:max-h-[calc(100vh-3rem)]' }}">
      <h2 id="wn-heading" class="mb-1 flex items-baseline gap-2 text-lg font-semibold">Notatki <span class="text-sm font-normal text-bs-muted">{{ count($workshopNotes) }}</span></h2>
      <p class="mb-4 text-sm text-bs-muted">Widoczne dla całego zespołu. Trafiają do podsumowania A4.</p>

      <ol class="-mr-2 mb-4 flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto pr-2" data-bs-notes-list>
        @forelse ($workshopNotes as $note)
          <li class="group rounded-xl border border-bs-border bg-bs-surface/60 px-3 py-2">
            <div class="mb-1 flex items-center justify-between gap-2">
              <span class="text-xs font-semibold {{ $note['user'] === $me ? 'text-bs-link' : '' }}">{{ $note['user'] === $me ? 'Ty' : $note['name'] }} <span class="font-normal text-bs-muted">· {{ $note['time'] }}</span></span>
              @if ($canEdit && $note['user'] === $me)
                <button type="button" data-bs-note-delete="{{ $note['uuid'] }}" aria-label="Usuń notatkę" class="inline-flex size-7 items-center justify-center rounded-full text-bs-muted opacity-60 hover:bg-bs-accent-soft hover:text-bs-danger hover:opacity-100 group-hover:opacity-100">✕</button>
              @endif
            </div>
            <p class="whitespace-pre-line break-words text-sm">{{ $note['body'] }}</p>
          </li>
        @empty
          <li class="text-sm text-bs-muted">Brak notatek — dodaj pierwszą.</li>
        @endforelse
      </ol>

      @if ($canEdit)
        <form data-bs-note-form class="flex flex-col gap-2">
          <label for="wn-input" class="sr-only">Nowa notatka</label>
          <textarea id="wn-input" rows="3" maxlength="5000" data-bs-field="n-{{ $session['uuid'] }}" placeholder="Zanotuj coś z warsztatu… (Enter dodaje, Shift+Enter nowa linia)"
            class="max-h-60 min-h-20 w-full resize-none rounded-xl border border-dashed border-bs-accent/50 bg-bs-accent-soft/40 px-3 py-2 text-sm"></textarea>
          <div><x-bstorm.button type="submit" size="sm"><x-bstorm.icon name="plus" size="16" />Dodaj notatkę</x-bstorm.button></div>
        </form>
      @endif
    </aside>

    @if ($kind === 'concept')
      @include('brainstormer.discovery.partials.cases', ['cases' => $cases])
    @endif
    </div>
    </div>
    </div>
  @endif
@endsection
