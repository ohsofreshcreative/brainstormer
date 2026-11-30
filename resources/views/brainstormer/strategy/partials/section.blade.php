{{-- Sekcja raportu: plansze 16:9 (otwarcie + treść), podstawa/pewność, braki, założenia, znaczniki „nieaktualna” --}}
@php
  $B = \App\Brainstormer\Strategy\Blocks::class;
  $origins = \App\Brainstormer\Strategy\DocumentService::ORIGINS;
  $blocks = $B::flatten($section);
  $marks = $stale ?? [];
  $readonly ??= false;
  $sectionHeading ??= 'h2';
  $blockHeading = $sectionHeading === 'h2' ? 'h4' : 'h5';
  $pageHeading = $sectionHeading === 'h2' ? 'h3' : 'h4';
  $pageNo ??= null;
@endphp
<section id="s-{{ $section['key'] }}" aria-labelledby="s-{{ $section['key'] }}-h" class="min-w-0 scroll-mt-6 bs-glass rounded-bs-card p-5" data-section="{{ $section['key'] }}">
  <div class="flex flex-wrap items-start justify-between gap-3">
    <div class="min-w-0">
      <{{ $sectionHeading }} id="s-{{ $section['key'] }}-h" class="break-words text-lg font-semibold">{{ $section['title'] }}</{{ $sectionHeading }}>
      <p class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-sm text-bs-muted">
        <span>{{ $origins[$section['origin']] ?? $section['origin'] }}@if ($section['edited']) · poprawiona ręcznie @endif</span>
        <span>Pewność sekcji: <strong class="font-medium text-bs-text">{{ $B::CONFIDENCE[$section['confidence']] ?? $section['confidence'] }}</strong></span>
        @if ($section['hidden'])<span class="text-bs-warning">Ukryta w raporcie</span>@endif
      </p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
      @if ($marks)<x-bstorm.status status="stale" label="Nieaktualna" />@endif
      @if (! empty($pendingCount))
        <x-bstorm.status status="review" :label="'Propozycje: ' . $pendingCount" />
      @endif
    </div>
  </div>

  @if ($marks)
    <x-bstorm.state type="stale" title="Wiedza zmieniła się od zbudowania tej sekcji" class="mt-4">
      <p>Zmienione wpisy, na których opiera się sekcja:</p>
      <ul class="mt-1 list-disc pl-5">
        @foreach ($marks as $mark)
          <li class="break-words"><a href="{{ $projectBase }}/wiedza/{{ $mark['item_uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $mark['item_title'] }}</a> · {{ $mark['event_kind'] === 'withdrawn' ? 'wycofano zatwierdzenie' : 'nowa zatwierdzona rewizja' }}</li>
        @endforeach
      </ul>
      <p class="mt-1">Treść sekcji nie została zmieniona. Zleć nową propozycję z nowszego snapshotu albo oznacz zmiany jako przejrzane.</p>
      @if (! $readonly && $canEdit)
        <x-slot:actions>
          <form method="post" action="{{ $docBase }}">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="do" value="ack">
            <input type="hidden" name="section" value="{{ $section['key'] }}">
            <x-bstorm.button type="submit" variant="secondary" size="sm">Oznacz jako przejrzane</x-bstorm.button>
          </form>
        </x-slot:actions>
      @endif
    </x-bstorm.state>
  @endif

  @if ($section['gaps'] || $section['assumptions'])
    <div class="mt-4 grid gap-3 md:grid-cols-2">
      @if ($section['gaps'])
        <div class="min-w-0 rounded-lg border border-bs-warning bg-bs-warning-soft p-3">
          <p class="font-medium"><span aria-hidden="true">⚠ </span>Braki danych ({{ count($section['gaps']) }})</p>
          <ul class="mt-1 list-disc pl-5 text-sm">
            @foreach ($section['gaps'] as $gap)
              <li class="break-words">{{ $gap['text'] }}@if ($gap['refs']) · <span class="text-bs-muted">wpis „brak” w wiedzy</span>@endif @if ($gap['origin'] === 'ai') · <span class="text-bs-muted">wskazane w propozycji AI</span>@endif</li>
            @endforeach
          </ul>
        </div>
      @endif
      @if ($section['assumptions'])
        <div class="min-w-0 rounded-lg border border-bs-border-strong bg-bs-workspace p-3">
          <p class="font-medium">Założenia ({{ count($section['assumptions']) }})</p>
          <ul class="mt-1 list-disc pl-5 text-sm">@foreach ($section['assumptions'] as $a)<li class="break-words">{{ $a }}</li>@endforeach</ul>
        </div>
      @endif
    </div>
  @endif

  @if ($blocks === [])
    <x-bstorm.state type="empty" title="Sekcja bez treści" class="mt-4">
      {{ $templateSection['purpose'] ?? '' }} Wygeneruj propozycję AI albo dodaj treść ręcznie — nic nie trafia do raportu bez Twojej decyzji.
    </x-bstorm.state>
  @else
    <ol class="mt-4 flex flex-col gap-4" aria-label="Plansze sekcji {{ $section['title'] }}">
      @foreach ($section['pages'] as $page)
        @continue(($page['type'] === 'section' && $page['blocks'] === []) || ! empty($page['hidden']))
        <li class="min-w-0 rounded-lg border border-bs-border bg-bs-workspace p-3" data-page-type="{{ $page['type'] }}">
          <{{ $pageHeading }} class="mb-2 text-sm font-medium text-bs-muted">Plansza {{ $loop->iteration }} z {{ count($section['pages']) }} · {{ ['two_col' => 'dwie kolumny', 'three_col' => 'trzy kolumny'][$page['layout']] ?? 'jedna kolumna' }} · 16:9</{{ $pageHeading }}>
          <div class="grid gap-3 {{ ['two_col' => 'lg:grid-cols-2', 'three_col' => 'lg:grid-cols-3'][$page['layout']] ?? '' }}">
            @foreach ($page['blocks'] as $block)
              @include('brainstormer.strategy.partials.block', ['block' => $block, 'headingLevel' => $blockHeading])
            @endforeach
          </div>
        </li>
      @endforeach
    </ol>
  @endif

  @if (! $readonly && $canEdit)
    <div class="mt-4 flex flex-wrap gap-3 border-t border-bs-border pt-4">
      <x-bstorm.button :href="$docBase . '/sekcje/' . $section['key']" variant="secondary" size="sm">Popraw sekcję<span class="sr-only"> „{{ $section['title'] }}”</span></x-bstorm.button>
      <x-bstorm.button :href="$docBase . '?sekcja=' . $section['key'] . '#generuj'" variant="ghost" size="sm">Wygeneruj propozycję sekcji<span class="sr-only"> „{{ $section['title'] }}”</span></x-bstorm.button>
      @if (! empty($pendingCount))
        <x-bstorm.button :href="$docBase . '#propozycje'" variant="ghost" size="sm">Przejrzyj propozycje ({{ $pendingCount }})</x-bstorm.button>
      @endif
    </div>
  @endif
</section>
