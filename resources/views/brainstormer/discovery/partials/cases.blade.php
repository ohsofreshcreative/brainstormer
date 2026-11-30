{{-- Warsztat koncepcyjny: realizacje w prawym panelu (wybór po nazwie), najpierw z branży klienta. Argument do rozmowy — tylko tutaj, nie w widoku dla klienta. --}}
@php
  $list = collect($cases['groups'])->flatMap(fn ($g) => $g['cases'])->sortByDesc('match')->values()->all();
@endphp

<section aria-labelledby="cases-heading" class="bs-glass flex min-w-0 flex-col gap-4 rounded-bs-card p-5" data-bs-cases data-count="{{ count($list) }}">
  <div class="flex items-baseline justify-between gap-2">
    <h2 id="cases-heading" class="text-lg font-semibold">Realizacje <span class="text-sm font-normal text-bs-muted">{{ count($list) }}</span></h2>
    <a href="{{ \App\Brainstormer\Support\Config::url('realizacje') }}" class="text-sm font-medium text-bs-link hover:underline">+ Dodaj</a>
  </div>

  @if ($canEdit)
    <form method="post" class="flex flex-col gap-1.5">
      <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
      <input type="hidden" name="do" value="industry">
      <label for="client-industry" class="text-xs font-semibold uppercase tracking-wider text-bs-muted">Branża klienta</label>
      <div class="flex items-stretch gap-2">
        <input id="client-industry" name="industry" maxlength="190" value="{{ $cases['industry'] }}" placeholder="np. produkcja tekstyliów"
          class="min-h-10 min-w-0 flex-1 rounded-lg border border-bs-border-strong bg-bs-surface px-3 text-sm">
        <button type="submit" class="shrink-0 rounded-lg border border-bs-border-strong px-3 text-sm font-medium hover:border-bs-accent">Zapisz</button>
      </div>
    </form>
  @endif

  @if (count($list) > 1)
    <div class="flex flex-wrap gap-1.5" role="tablist" aria-label="Wybierz realizację">
      @foreach ($list as $i => $c)
        <button type="button" role="tab" data-bs-case-go="{{ $i }}" aria-selected="{{ $i === 0 ? 'true' : 'false' }}"
          class="max-w-full truncate rounded-full border border-bs-border-strong px-3 py-1 text-sm font-medium hover:border-bs-accent aria-selected:border-bs-accent aria-selected:bg-bs-accent aria-selected:text-white">{{ $c['title'] }}</button>
      @endforeach
    </div>
  @endif

  @forelse ($list as $i => $c)
    <article data-bs-case-slide="{{ $i }}" @if ($i !== 0) hidden @endif class="flex min-w-0 flex-col gap-4 break-words [overflow-wrap:anywhere]">
      <button type="button" data-bs-case-open="{{ $i }}" class="group relative block overflow-hidden rounded-xl border border-bs-border" aria-label="Powiększ: {{ $c['title'] }}">
        @if ($c['image'])
          <img src="{{ $c['image'] }}" alt="" loading="lazy" class="aspect-video w-full object-cover object-top transition group-hover:scale-[1.02]">
        @else
          <span class="flex aspect-video w-full items-center justify-center bg-bs-surface text-sm text-bs-muted">{{ $c['url'] ? parse_url($c['url'], PHP_URL_HOST) : 'Brak podglądu' }}</span>
        @endif
        @if ($c['metric_value'])
          <span class="absolute bottom-2 left-2 rounded-lg bg-bs-workspace/90 px-2.5 py-1 text-sm backdrop-blur"><b class="text-bs-link">{{ $c['metric_value'] }}</b> {{ $c['metric_label'] }}</span>
        @endif
      </button>

      <div class="flex flex-col gap-1">
        <p class="text-xs font-semibold uppercase tracking-wider text-bs-link">{{ $c['need_label'] }}@if ($c['industry']) · {{ $c['industry'] }}@endif</p>
        <h3 class="text-lg font-bold leading-snug">{{ $c['title'] }}@if ($c['match']) <span class="ml-1 align-middle rounded-full bg-bs-accent-soft px-2 py-0.5 text-xs font-semibold text-bs-link">ta sama branża</span>@endif</h3>
        @if ($c['summary'])<p class="text-sm text-bs-muted">{{ $c['summary'] }}</p>@endif
      </div>

      @if ($c['argument'])
        <div class="border-l-2 border-bs-accent pl-3">
          <p class="mb-0.5 text-xs font-semibold uppercase tracking-wider text-bs-muted">Argument do rozmowy</p>
          <p class="whitespace-pre-line text-sm">{{ $c['argument'] }}</p>
        </div>
      @endif

      <x-bstorm.button type="button" variant="secondary" data-bs-case-open="{{ $i }}"><x-bstorm.icon name="ux" size="18" />Powiększ i pokaż klientowi</x-bstorm.button>
    </article>
  @empty
    <p class="text-sm text-bs-muted">Biblioteka jest pusta. <a href="{{ \App\Brainstormer\Support\Config::url('realizacje') }}" class="font-medium text-bs-link hover:underline">Dodaj realizacje</a>.</p>
  @endforelse
</section>
