{{-- Blok dokumentu (bstorm.page_block.v1): wyłącznie kontrolowane typy, treść jako tekst (bez HTML/SVG z danych) --}}
@php
  $B = \App\Brainstormer\Strategy\Blocks::class;
  $basisTone = ['evidence' => 'text-bs-success', 'mixed' => 'text-bs-info', 'hypothesis' => 'text-bs-warning', 'none' => 'text-bs-muted'][$block['basis']] ?? 'text-bs-muted';
  $h = $headingLevel ?? 'h4';
  $num = fn ($v) => $B::number($v);
  $period = fn ($p) => $B::PERIODS[$p] ?? $p;
@endphp
<div class="min-w-0 break-words rounded-lg border border-bs-border bg-bs-surface p-4" data-block-type="{{ $block['type'] }}" data-basis="{{ $block['basis'] }}">
  <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs font-medium uppercase tracking-wide text-bs-muted">
    <span>{{ $B::TYPES[$block['type']] ?? $block['type'] }}</span>
    @if ($B::isProposal($block))
      <span class="normal-case tracking-normal text-bs-info">Propozycja strategii (moduł)</span>
    @else
      <span class="normal-case tracking-normal text-bs-success">Baza wiedzy</span>
    @endif
    <span class="{{ $basisTone }} normal-case tracking-normal">Podstawa: {{ $B::BASIS[$block['basis']] ?? $block['basis'] }}</span>
    <span class="normal-case tracking-normal">Pewność: {{ $B::CONFIDENCE[$block['confidence']] ?? $block['confidence'] }}</span>
  </p>

  @if (! empty($block['title']) && $block['type'] !== 'persona')
    <{{ $h }} class="mt-2 break-words font-semibold">{{ $block['title'] }}</{{ $h }}>
  @endif

  @switch($block['type'])
    @case('text')
    @case('card')
      <p class="mt-1 whitespace-pre-line break-words">{{ $block['text'] }}</p>
      @break
    @case('list')
      <ul class="mt-1 list-disc space-y-0.5 pl-5">@foreach ($block['items'] as $item)<li class="break-words">{{ $item }}</li>@endforeach</ul>
      @break
    @case('table')
      <div class="mt-2 overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead><tr>@foreach ($block['columns'] as $col)<th scope="col" class="border-b border-bs-border py-1 pr-3 font-semibold">{{ $col }}</th>@endforeach</tr></thead>
          <tbody>@foreach ($block['rows'] as $row)<tr class="border-b border-bs-border last:border-0">@foreach ($row as $cell)<td class="break-words py-1 pr-3 align-top">{{ $cell }}</td>@endforeach</tr>@endforeach</tbody>
        </table>
      </div>
      @break
    @case('persona')
      @php $p = $block['persona']; @endphp
      <{{ $h }} class="mt-2 break-words font-semibold">{{ $p['name'] }}@if (! empty($p['role']))<span class="font-normal text-bs-muted"> — {{ $p['role'] }}</span>@endif</{{ $h }}>
      @if ($p['basis'] === 'research')
        <p class="mt-1 text-sm text-bs-success"><span aria-hidden="true">✓ </span>Persona oparta na zatwierdzonych faktach (źródła poniżej).</p>
      @else
        <p class="mt-1 rounded-md bg-bs-warning-soft px-2 py-1 text-sm text-bs-warning"><span aria-hidden="true">⚠ </span>Proto-persona (hipoteza) — nie jest wynikiem przeprowadzonych badań użytkowników. Wymaga weryfikacji.</p>
      @endif
      <dl class="mt-2 grid gap-3 sm:grid-cols-3">
        @foreach (['goals' => 'Cele', 'needs' => 'Potrzeby', 'pains' => 'Problemy'] as $field => $label)
          <div class="min-w-0">
            <dt class="text-sm font-medium">{{ $label }}</dt>
            <dd>@if (! empty($p[$field]))<ul class="list-disc pl-5 text-sm">@foreach ($p[$field] as $v)<li class="break-words">{{ $v }}</li>@endforeach</ul>@else<span class="text-sm text-bs-muted">brak danych</span>@endif</dd>
          </div>
        @endforeach
      </dl>
      @break
    @case('swot')
      <dl class="mt-2 grid gap-3 sm:grid-cols-2">
        @foreach (['strengths' => 'Mocne strony', 'weaknesses' => 'Słabe strony', 'opportunities' => 'Szanse', 'threats' => 'Zagrożenia'] as $q => $label)
          <div class="min-w-0 rounded-md bg-bs-workspace p-2">
            <dt class="text-sm font-medium">{{ $label }}</dt>
            <dd>@if (! empty($block['quadrants'][$q]))<ul class="list-disc pl-5 text-sm">@foreach ($block['quadrants'][$q] as $v)<li class="break-words">{{ $v }}</li>@endforeach</ul>@else<span class="text-sm text-bs-muted">brak</span>@endif</dd>
          </div>
        @endforeach
      </dl>
      @break
    @case('journey')
      <ol class="mt-2 grid gap-3 md:grid-cols-2 xl:grid-cols-4" aria-label="Etapy ścieżki">
        @foreach ($block['stages'] as $stage)
          <li class="min-w-0 rounded-md border border-bs-border p-2">
            <p class="break-words font-medium"><span class="text-bs-link">{{ $loop->iteration }}.</span> {{ $stage['name'] }}</p>
            @if (! empty($stage['emotion']))<p class="text-sm text-bs-muted">Emocja: {{ $B::EMOTIONS[$stage['emotion']] ?? $stage['emotion'] }}</p>@endif
            @foreach (['actions' => 'Działania', 'barriers' => 'Bariery', 'opportunities' => 'Szanse'] as $field => $label)
              @if (! empty($stage[$field]))
                <p class="mt-1 text-sm font-medium">{{ $label }}</p>
                <ul class="list-disc pl-5 text-sm">@foreach ($stage[$field] as $v)<li class="break-words">{{ $v }}</li>@endforeach</ul>
              @endif
            @endforeach
          </li>
        @endforeach
      </ol>
      @break
    @case('ia')
      <ul class="mt-2 space-y-1" aria-label="Drzewo architektury informacji">
        @foreach ($block['tree'] as $node)
          <li class="break-words"><span class="font-medium">{{ $node['label'] }}</span>
            @if (! empty($node['children']))
              <ul class="ml-4 mt-1 space-y-1 border-l-2 border-bs-border pl-3">
                @foreach ($node['children'] as $child)
                  <li class="break-words">{{ $child['label'] }}
                    @if (! empty($child['children']))
                      <ul class="ml-4 mt-1 space-y-1 border-l-2 border-bs-border pl-3 text-sm">@foreach ($child['children'] as $leaf)<li class="break-words">{{ $leaf['label'] }}</li>@endforeach</ul>
                    @endif
                  </li>
                @endforeach
              </ul>
            @endif
          </li>
        @endforeach
      </ul>
      @break
    @case('flow')
      <ol class="mt-2 flex flex-wrap items-center gap-2" aria-label="Kroki">
        @foreach ($block['steps'] as $step)
          <li class="min-w-0 max-w-full rounded-md border border-bs-border px-2 py-1 text-sm"><span class="font-semibold text-bs-link">{{ $loop->iteration }}.</span> <span class="break-words">{{ $step }}</span></li>
        @endforeach
      </ol>
      @break
    @case('recommendation')
      <dl class="mt-2 grid gap-x-3 gap-y-1 text-sm sm:grid-cols-[auto_minmax(0,1fr)]">
        <dt class="font-medium">Uzasadnienie</dt><dd class="whitespace-pre-line break-words">{{ $block['rationale'] }}</dd>
        <dt class="font-medium">Priorytet</dt><dd>{{ $B::PRIORITIES[$block['priority']] ?? $block['priority'] }}</dd>
        <dt class="font-medium">Cel pomiaru</dt><dd class="break-words">{{ $block['metric'] }}</dd>
      </dl>
      @break
    @case('kpi')
      <div class="mt-2 overflow-x-auto">
        <table class="w-full text-left text-sm">
          <thead><tr>@foreach (['KPI', 'Jednostka', 'Okres', 'Baseline', 'Cel', 'Wartość rzeczywista', 'Założenie'] as $col)<th scope="col" class="border-b border-bs-border py-1 pr-3 font-semibold">{{ $col }}</th>@endforeach</tr></thead>
          <tbody>
            @foreach ($block['kpis'] as $row)
              <tr class="border-b border-bs-border last:border-0">
                <td class="break-words py-1 pr-3 align-top">{{ $row['metric'] }}</td>
                <td class="break-words py-1 pr-3 align-top">{{ $row['unit'] }}</td>
                <td class="py-1 pr-3 align-top">{{ $period($row['period']) }}</td>
                <td class="py-1 pr-3 align-top">@if ($row['baseline'] === null)<span class="text-bs-warning">brak danych</span>@else{{ $num($row['baseline']) }}@endif</td>
                <td class="py-1 pr-3 align-top">{{ $num($row['target']) }} <span class="text-bs-muted">(cel — prognoza)</span></td>
                <td class="break-words py-1 pr-3 align-top">@if (($row['actual'] ?? null) === null)<span class="text-bs-muted">brak pomiaru</span>@else{{ $num($row['actual']) }} <span class="text-bs-muted">(ręcznie: {{ $row['actual_source'] }})</span>@endif</td>
                <td class="break-words py-1 pr-3 align-top">{{ $row['assumption'] }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      <p class="mt-1 text-sm text-bs-muted">Brak baseline to brak danych, nie zero. Cel jest prognozą, nie gwarancją wyniku.</p>
      @break
    @case('budget')
      <p class="mt-1 text-sm">Waluta: <strong>{{ $block['currency'] }}</strong> · okres: <strong>{{ $period($block['period']) }}</strong></p>
      <div class="mt-2 grid gap-3 md:grid-cols-2">
        @foreach ($block['scenarios'] as $sc)
          <div class="min-w-0 rounded-md border border-bs-border p-2">
            <p class="break-words font-medium">{{ $sc['name'] }}: {{ $B::money($sc['amount']) }} {{ $block['currency'] }} <span class="font-normal text-bs-muted">/ {{ $period($block['period']) }}</span></p>
            @if (! empty($sc['items']))
              <ul class="mt-1 list-disc pl-5 text-sm">@foreach ($sc['items'] as $item)<li class="break-words">{{ $item['label'] }} — {{ $B::money($item['amount']) }} {{ $block['currency'] }}</li>@endforeach</ul>
            @endif
            <p class="mt-1 text-sm font-medium">Założenia</p>
            <ul class="list-disc pl-5 text-sm">@foreach ($sc['assumptions'] as $a)<li class="break-words">{{ $a }}</li>@endforeach</ul>
          </div>
        @endforeach
      </div>
      <p class="mt-1 text-sm text-bs-muted">Scenariusze budżetu są prognozą, nie gwarancją wyniku.</p>
      @break
    @case('funnel')
      <ol class="mt-2 grid gap-3 md:grid-cols-3" aria-label="Etapy lejka">
        @foreach ($B::FUNNEL as $stageKey => $stageLabel)
          @php $st = $block['funnel'][$stageKey] ?? []; @endphp
          <li class="min-w-0 rounded-md border border-bs-border p-2">
            <p class="break-words font-medium">{{ $stageLabel }}</p>
            <p class="break-words text-sm">{{ $st['goal'] ?? '' }}</p>
            @foreach (['channels' => 'Kanały', 'content' => 'Treści', 'kpis' => 'Mierniki'] as $field => $label)
              @if (! empty($st[$field]))
                <p class="mt-1 text-sm font-medium">{{ $label }}</p>
                <ul class="list-disc pl-5 text-sm">@foreach ($st[$field] as $v)<li class="break-words">{{ $v }}</li>@endforeach</ul>
              @endif
            @endforeach
          </li>
        @endforeach
      </ol>
      @break
    @case('campaign')
    @case('channel')
      <dl class="mt-2 flex min-w-0 flex-col gap-1 text-sm">
        @foreach (['objective' => 'Cel', 'audience' => 'Odbiorcy', 'role' => 'Rola kanału', 'timing' => 'Okres', 'message' => 'Komunikat', 'cadence' => 'Częstotliwość'] as $field => $label)
          @if (! empty($block[$field]))<dt class="font-medium">{{ $label }}</dt><dd class="break-words">{{ $block[$field] }}</dd>@endif
        @endforeach
        @foreach (['channels' => 'Kanały', 'content' => 'Treści'] as $field => $label)
          @if (! empty($block[$field]))<dt class="font-medium">{{ $label }}</dt><dd class="break-words">{{ implode(', ', $block[$field]) }}</dd>@endif
        @endforeach
        <dt class="font-medium">Założenia</dt>
        <dd>@if (! empty($block['assumptions']))<ul class="list-disc pl-5">@foreach ($block['assumptions'] as $a)<li class="break-words">{{ $a }}</li>@endforeach</ul>@else<span class="text-bs-warning">brak — uzupełnij</span>@endif</dd>
      </dl>
      @if ($block['type'] === 'campaign')<p class="mt-1 text-sm text-bs-muted">Propozycja kampanii — nie jest uruchamiana w systemach reklamowych.</p>@endif
      @break
    @default
      <p class="mt-1 text-sm text-bs-muted">Blok {{ $block['type'] }} — podgląd w edytorze (etap 11).</p>
  @endswitch

  @if ($block['refs'])
    <div class="mt-3 border-t border-bs-border pt-2 text-sm">
      <span class="font-medium">Źródła:</span>
      <ul class="mt-0.5 flex flex-col gap-0.5">
        @foreach ($block['refs'] as $token)
          @php $ref = $refLabels[$token] ?? null; @endphp
          <li class="break-words">
            @if ($ref)
              <a href="{{ $projectBase }}/wiedza/{{ $ref['uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $ref['title'] }}</a>
              <span class="text-bs-muted">· {{ \App\Brainstormer\Knowledge\Catalog::TYPES[$ref['type']] ?? $ref['type'] }}</span>
            @else
              <span class="text-bs-muted">Źródło niedostępne (usunięte lub poza projektem)</span>
            @endif
          </li>
        @endforeach
      </ul>
    </div>
  @else
    <p class="mt-3 border-t border-bs-border pt-2 text-sm text-bs-muted"><span aria-hidden="true">⚠ </span>Bez odwołań do wiedzy — założenie do weryfikacji.</p>
  @endif
</div>
