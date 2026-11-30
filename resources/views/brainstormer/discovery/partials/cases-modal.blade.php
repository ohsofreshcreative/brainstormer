{{-- Widok realizacji dla klienta (udostępnianie ekranu): podgląd strony (iframe w skali, jak okno przeglądarki) + informacje. Bez argumentu do rozmowy. --}}
@php
  $list = collect($cases['groups'])->flatMap(fn ($g) => $g['cases'])->sortByDesc('match')->values()->all();
@endphp

@if ($list)
  <div data-bs-case-modal hidden role="dialog" aria-modal="true" aria-label="Realizacja" class="fixed inset-0 z-50 flex bg-black/75 p-3 backdrop-blur-sm sm:p-6">
    <div class="flex min-h-0 w-full flex-col overflow-hidden rounded-bs-card border border-bs-border bg-bs-workspace shadow-2xl">
      <header class="relative flex justify-center px-14 pb-2 pt-5">
        <div class="flex max-w-full gap-3 overflow-x-auto pb-2" role="tablist" aria-label="Realizacje">
          @foreach ($list as $i => $c)
            <button type="button" role="tab" data-bs-case-go="{{ $i }}" aria-selected="false"
              class="group flex w-40 shrink-0 flex-col overflow-hidden rounded-lg border-2 border-bs-border bg-bs-surface text-left opacity-70 transition hover:opacity-100 aria-selected:border-bs-accent aria-selected:opacity-100">
              @if ($c['image'])
                <img src="{{ $c['image'] }}" alt="" loading="lazy" class="h-14 w-full object-cover object-top">
              @else
                <span class="flex h-14 w-full items-center justify-center bg-bs-workspace text-xs text-bs-muted">Brak podglądu</span>
              @endif
              <span class="truncate px-2 py-1 text-center text-xs font-semibold">{{ $c['title'] }}</span>
            </button>
          @endforeach
        </div>
        <button type="button" data-bs-case-close aria-label="Zamknij (Esc)" class="absolute right-4 top-4 inline-flex size-10 items-center justify-center rounded-full text-bs-muted hover:bg-bs-accent-soft hover:text-bs-text">✕</button>
      </header>

      @foreach ($list as $i => $c)
        <div data-bs-case-full="{{ $i }}" hidden class="min-h-0 flex-1 overflow-y-auto px-5 pb-8 lg:px-10">
        <div class="mx-auto grid min-h-full max-w-[110rem] items-center gap-10 py-4 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] lg:gap-16">
          {{-- Podgląd: okno przeglądarki ze stroną renderowaną w 1440 px i pomniejszoną do ramki --}}
          <div class="flex aspect-video w-full min-w-0 flex-col overflow-hidden rounded-2xl border border-bs-border bg-bs-surface shadow-2xl">
            <div class="flex items-center gap-3 border-b border-bs-border px-3 py-2">
              <span class="flex gap-1.5" aria-hidden="true"><span class="size-2.5 rounded-full bg-bs-border-strong"></span><span class="size-2.5 rounded-full bg-bs-border-strong"></span><span class="size-2.5 rounded-full bg-bs-border-strong"></span></span>
              <span class="min-w-0 flex-1 truncate rounded-full bg-bs-workspace px-3 py-1 text-xs text-bs-muted">{{ $c['url'] ?: 'Zrzut ekranu' }}</span>
              @if ($c['url'])<a href="{{ $c['url'] }}" target="_blank" rel="noopener noreferrer" class="shrink-0 text-xs font-medium text-bs-link hover:underline">Nowa karta ↗</a>@endif
            </div>
            <div class="relative min-h-0 flex-1 overflow-hidden" data-bs-frame-box>
              @if ($c['url'])
                <iframe data-src="{{ $c['url'] }}" title="Podgląd strony: {{ $c['title'] }}" loading="lazy" referrerpolicy="no-referrer"
                  sandbox="allow-scripts allow-same-origin allow-forms allow-popups" class="absolute left-0 top-0 origin-top-left border-0 bg-white" style="width: 1440px"></iframe>
              @elseif ($c['image'])
                <img src="{{ $c['image'] }}" alt="Zrzut ekranu: {{ $c['title'] }}" class="size-full object-cover object-top">
              @else
                <p class="absolute inset-0 m-auto h-fit text-center text-bs-muted">Brak linku i zrzutu ekranu.</p>
              @endif
            </div>
          </div>

          {{-- Informacje dla klienta --}}
          <div class="flex min-w-0 flex-col gap-3 break-words">
            <div>
              <p class="text-sm font-semibold uppercase tracking-wider text-bs-link">{{ $c['need_label'] }}@if ($c['industry']) · {{ $c['industry'] }}@endif @if ($c['year']) · {{ $c['year'] }}@endif</p>
              <h2 class="mt-1 break-words text-4xl font-bold leading-tight">{{ $c['title'] }}</h2>
              @if ($c['summary'])<p class="mb-2 mt-2 text-lg text-bs-muted">{{ $c['summary'] }}</p>@endif
            </div>

            @if ($c['metric_value'])
              <div class="relative overflow-hidden rounded-2xl border border-bs-accent/50 bg-gradient-to-br from-bs-accent/35 via-bs-accent-soft to-bs-workspace px-6 py-5 shadow-[0_0_40px_-8px] shadow-bs-accent/50">
                <span aria-hidden="true" class="pointer-events-none absolute -right-10 -top-12 size-44 rounded-full bg-bs-accent/40 blur-3xl"></span>
                <p class="relative text-5xl font-bold tracking-tight text-white">{{ $c['metric_value'] }}</p>
                <p class="relative mt-1 text-lg font-medium text-bs-text">{{ $c['metric_label'] }}</p>
              </div>
            @endif

            @if ($c['challenge'])
              <div class="rounded-xl border border-bs-accent/40 p-4"><p class="mb-1 text-xs font-semibold uppercase tracking-wider text-bs-link">Wyzwanie</p><p class="whitespace-pre-line">{{ $c['challenge'] }}</p></div>
            @endif

            @if ($c['company_gain'] || $c['client_gain'])
              <div class="grid gap-3 xl:grid-cols-2">
                @if ($c['company_gain'])<div class="rounded-xl border border-bs-accent/40 p-4"><p class="mb-1 text-xs font-semibold uppercase tracking-wider text-bs-link">Co zyskała firma</p><p class="whitespace-pre-line">{{ $c['company_gain'] }}</p></div>@endif
                @if ($c['client_gain'])<div class="rounded-xl border border-bs-accent/40 p-4"><p class="mb-1 text-xs font-semibold uppercase tracking-wider text-bs-link">Co zyskali jej klienci</p><p class="whitespace-pre-line">{{ $c['client_gain'] }}</p></div>@endif
              </div>
            @endif

            @if ($c['scope'] || $c['show_on_screen'])
              <div class="grid gap-3 xl:grid-cols-2">
                @if ($c['scope'])
                  <div class="rounded-xl border border-bs-accent/40 p-4">
                    <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-bs-link">Zakres prac</p>
                    <ul class="flex flex-wrap gap-1.5">
                      @foreach (array_filter(array_map('trim', explode(',', $c['scope']))) as $tag)
                        <li class="rounded-full border border-bs-accent/50 px-2.5 py-0.5 text-sm">{{ $tag }}</li>
                      @endforeach
                    </ul>
                  </div>
                @endif
                @if ($c['show_on_screen'])
                  <div class="rounded-xl border border-bs-accent/40 p-4"><p class="mb-1 text-xs font-semibold uppercase tracking-wider text-bs-link">Na stronie zobaczysz</p><p class="whitespace-pre-line">{{ $c['show_on_screen'] }}</p></div>
                @endif
              </div>
            @endif

            @if ($c['metric_value'])
              <p class="text-xs text-bs-muted">Wskaźnik dotyczy całego projektu, nie pojedynczej funkcji.</p>
            @endif
          </div>
        </div>
        </div>
      @endforeach
    </div>
  </div>
@endif
