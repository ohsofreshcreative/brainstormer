{{-- Karta realizacji do pokazania klientowi (warsztat koncepcyjny i podgląd w bibliotece) --}}
<article class="flex flex-col gap-4 rounded-bs-card border border-bs-border bg-bs-surface p-5">
  <div class="flex flex-col gap-4 sm:flex-row">
    @if ($case['image'])
      <img src="{{ $case['image'] }}" alt="Zrzut ekranu: {{ $case['title'] }}" loading="lazy" class="aspect-[4/3] w-full shrink-0 rounded-xl object-cover object-top sm:w-64">
    @endif
    <div class="flex min-w-0 flex-col gap-2">
      <p class="text-xs font-semibold uppercase tracking-wider text-bs-link">{{ $case['need_label'] }}@if ($case['industry']) · {{ $case['industry'] }}@endif</p>
      <h3 class="break-words text-2xl font-bold">{{ $case['title'] }}</h3>
      @if ($case['summary'])<p class="font-medium">{{ $case['summary'] }}</p>@endif
      @if ($case['url'])<a href="{{ $case['url'] }}" target="_blank" rel="noopener noreferrer" class="font-semibold text-bs-link hover:underline">Otwórz pełną realizację ↗</a>@endif
    </div>
  </div>

  @if ($case['metric_value'])
    <div class="rounded-xl bg-bs-accent-soft px-5 py-4">
      <p class="text-4xl font-bold text-bs-link">{{ $case['metric_value'] }}</p>
      <p class="font-medium">{{ $case['metric_label'] }}</p>
    </div>
  @endif

  @if ($case['company_gain'] || $case['client_gain'])
    <div class="grid gap-3 md:grid-cols-2">
      @if ($case['company_gain'])
        <div class="rounded-xl border border-bs-border p-4"><p class="mb-1 text-xs font-semibold uppercase tracking-wider text-bs-muted">Co zyskała firma</p><p class="whitespace-pre-line">{{ $case['company_gain'] }}</p></div>
      @endif
      @if ($case['client_gain'])
        <div class="rounded-xl border border-bs-border p-4"><p class="mb-1 text-xs font-semibold uppercase tracking-wider text-bs-muted">Co zyskali jej klienci</p><p class="whitespace-pre-line">{{ $case['client_gain'] }}</p></div>
      @endif
    </div>
  @endif

  @if ($case['show_on_screen'])
    <div class="rounded-r-xl border-l-4 border-bs-accent bg-bs-workspace/60 p-4"><p class="mb-1 text-xs font-semibold uppercase tracking-wider text-bs-muted">Co pokazać na ekranie</p><p class="whitespace-pre-line">{{ $case['show_on_screen'] }}</p></div>
  @endif

  @if ($case['metric_value'])
    <p class="text-xs text-bs-muted">Wskaźnik dotyczy całego projektu, nie pojedynczej funkcji.</p>
  @endif
</article>
