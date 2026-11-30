@extends('brainstormer.layouts.app')

@section('title', 'Poprawka sekcji · ' . $section['title'])

@php
  $B = \App\Brainstormer\Strategy\Blocks::class;
  $docBase = $strategyBase . '/' . $doc['uuid'];
  $blocks = $B::flatten($section);
  $pb = is_array($posted['blocks'] ?? null) ? $posted['blocks'] : [];
  $val = function (int $i, string $field, string $default) use ($posted, $pb) {
    return $posted !== null ? (string) ($pb[$i][$field] ?? '') : $default;
  };
  $lines = fn (array $list) => implode("\n", $list);
  $treeText = function (array $nodes, int $depth = 0) use (&$treeText) {
    $out = [];
    foreach ($nodes as $node) {
      $out[] = str_repeat('  ', $depth) . '- ' . $node['label'];
      if (! empty($node['children'])) {
        $out[] = $treeText($node['children'], $depth + 1);
      }
    }
    return implode("\n", array_filter($out, 'strlen'));
  };
  $blockError = collect($formErrors)->filter(fn ($m, $k) => str_starts_with((string) $k, 'block-'))->all();
  $control = 'w-full min-h-11 rounded-lg border border-bs-border-strong bg-bs-surface px-3 py-2 text-bs-text';
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4 text-sm"><a href="{{ $docBase }}#s-{{ $section['key'] }}" class="text-bs-link underline underline-offset-2">← {{ $doc['title'] }}</a></p>

  <x-bstorm.page-header :title="'Poprawka sekcji: ' . $section['title']" :eyebrow="$typeLabel . ' · prosty formularz (edytor plansz: etap 11)'" class="!mb-4">
    <x-slot:meta><span class="text-sm text-bs-muted">Rewizja dokumentu r{{ $doc['revision_no'] }} · zapis tworzy nową rewizję; poprzednie zostają w historii.</span></x-slot:meta>
  </x-bstorm.page-header>

  @foreach ($blockError as $field => $message)
    <x-bstorm.state type="error" title="Nie zapisano zmian" class="mb-6" live>{{ $message }} <a href="#{{ $field }}" class="font-medium underline underline-offset-2">Przejdź do bloku</a>.</x-bstorm.state>
  @endforeach
  @if (! empty($formErrors['new_text']))
    <x-bstorm.state type="error" title="Nie zapisano zmian" class="mb-6" live>{{ $formErrors['new_text'] }}</x-bstorm.state>
  @endif

  @if ($conflict)
    <x-bstorm.card title="Porównanie z bieżącą wersją" class="mb-6">
      <p class="mb-3 text-sm">W międzyczasie zapisano rewizję r{{ $conflict['revision_no'] }} ({{ $conflict['author'] }}). Poniżej różnice między bieżącą treścią sekcji a Twoją wersją z formularza. Formularz zachował Twoją treść i wskazuje teraz bieżącą wersję — ponowny zapis świadomie zastąpi sekcję Twoją wersją.</p>
      @include('brainstormer.knowledge.partials.diff', ['ops' => $conflict['diff'], 'label' => 'Bieżąca sekcja → Twoja wersja'])
    </x-bstorm.card>
  @endif

  @if (! $canEdit)
    <x-bstorm.state type="forbidden" title="Tylko odczyt">Poprawianie sekcji wymaga roli edytora.</x-bstorm.state>
  @else
    <form method="post" class="flex flex-col gap-6">
      <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
      <input type="hidden" name="lock_version" value="{{ $lock }}">

      <x-bstorm.card title="Sekcja">
        <div class="grid gap-4 md:grid-cols-2">
          <x-bstorm.field id="sec-title" name="title" label="Tytuł sekcji" maxlength="190" required :value="$posted['title'] ?? $section['title']" />
          <label class="inline-flex min-h-11 items-center gap-2 self-end">
            <input type="checkbox" name="hidden" value="1" @checked($posted !== null ? ! empty($posted['hidden']) : $section['hidden'])>
            <span>Ukryj sekcję w raporcie</span>
          </label>
          <x-bstorm.field id="sec-gaps" name="gaps" label="Braki danych (jeden w linii)" type="textarea" rows="4" hint="Braki ze snapshotu zachowują odwołanie do wpisu „brak”, dopóki nie zmienisz ich treści.">{{ $posted['gaps'] ?? $lines(array_column($section['gaps'], 'text')) }}</x-bstorm.field>
          <x-bstorm.field id="sec-assumptions" name="assumptions" label="Założenia (jedno w linii)" type="textarea" rows="4">{{ $posted['assumptions'] ?? $lines($section['assumptions']) }}</x-bstorm.field>
        </div>
      </x-bstorm.card>

      @foreach ($blocks as $i => $block)
        @php $t = $block['type']; $f = "blocks[{$i}]"; $id = "b{$i}"; @endphp
        <fieldset id="block-{{ $i }}" class="min-w-0 scroll-mt-6 rounded-xl border {{ isset($blockError['block-' . $i]) ? 'border-bs-danger' : 'border-bs-border' }} bg-bs-surface p-5" @if (isset($blockError['block-' . $i])) aria-describedby="block-{{ $i }}-error" @endif>
          <legend class="px-1 font-semibold">Blok {{ $i + 1 }}: {{ $B::TYPES[$t] ?? $t }}</legend>
          @if (isset($blockError['block-' . $i]))<p id="block-{{ $i }}-error" class="mb-3 text-sm text-bs-danger"><span aria-hidden="true">✕ </span>{{ $blockError['block-' . $i] }}</p>@endif
          <p class="mb-3 text-sm text-bs-muted">Podstawa: {{ $B::BASIS[$block['basis']] }} · pewność: {{ $B::CONFIDENCE[$block['confidence']] }} · źródeł: {{ count($block['refs']) }} (odwołania zostają bez zmian; zarządzanie źródłami w edytorze — etap 11)</p>
          <input type="hidden" name="{{ $f }}[id]" value="{{ $block['id'] }}">
          <div class="grid gap-4 md:grid-cols-2">
            @if ($t !== 'persona')
              <x-bstorm.field :id="$id . '-title'" :name="$f . '[title]'" label="Tytuł bloku" maxlength="190" :value="$val($i, 'title', $block['title'] ?? '')" :required="in_array($t, ['card', 'recommendation'], true)" />
            @endif
            @switch($t)
              @case('text')
              @case('card')
                <div class="md:col-span-2"><x-bstorm.field :id="$id . '-text'" :name="$f . '[text]'" label="Treść" type="textarea" rows="5" maxlength="4000" required>{{ $val($i, 'text', $block['text']) }}</x-bstorm.field></div>
                @break
              @case('list')
                <div class="md:col-span-2"><x-bstorm.field :id="$id . '-items'" :name="$f . '[items]'" label="Pozycje (jedna w linii)" type="textarea" rows="5" required>{{ $val($i, 'items', $lines($block['items'])) }}</x-bstorm.field></div>
                @break
              @case('flow')
                <div class="md:col-span-2"><x-bstorm.field :id="$id . '-steps'" :name="$f . '[steps]'" label="Kroki (jeden w linii)" type="textarea" rows="5" required>{{ $val($i, 'steps', $lines($block['steps'])) }}</x-bstorm.field></div>
                @break
              @case('table')
                <x-bstorm.field :id="$id . '-columns'" :name="$f . '[columns]'" label="Kolumny (oddziel znakiem |)" required :value="$val($i, 'columns', implode(' | ', $block['columns']))" />
                <div class="md:col-span-2"><x-bstorm.field :id="$id . '-rows'" :name="$f . '[rows]'" label="Wiersze (jeden w linii, komórki oddziel |)" type="textarea" rows="5" required>{{ $val($i, 'rows', $lines(array_map(fn ($r) => implode(' | ', $r), $block['rows']))) }}</x-bstorm.field></div>
                @break
              @case('persona')
                @php $p = $block['persona']; @endphp
                <x-bstorm.field :id="$id . '-name'" :name="$f . '[name]'" label="Nazwa persony" maxlength="120" required :value="$val($i, 'name', $p['name'])" />
                <x-bstorm.field :id="$id . '-role'" :name="$f . '[role]'" label="Rola" maxlength="190" :value="$val($i, 'role', $p['role'] ?? '')" />
                @foreach (['goals' => 'Cele', 'needs' => 'Potrzeby', 'pains' => 'Problemy'] as $pf => $pl)
                  <x-bstorm.field :id="$id . '-' . $pf" :name="$f . '[' . $pf . ']'" :label="$pl . ' (jeden w linii)'" type="textarea" rows="3">{{ $val($i, $pf, $lines($p[$pf] ?? [])) }}</x-bstorm.field>
                @endforeach
                <x-bstorm.field :id="$id . '-basis'" :name="$f . '[basis]'" label="Podstawa persony" type="select" :options="['hypothesis' => 'Proto-persona (hipoteza)', 'research' => 'Oparta na zatwierdzonych faktach']" :selected="$val($i, 'basis', $p['basis'])" hint="„Oparta na faktach” tylko gdy wszystkie źródła bloku to fakty — inaczej zapis zostanie odrzucony." />
                @break
              @case('swot')
                @foreach (['strengths' => 'Mocne strony', 'weaknesses' => 'Słabe strony', 'opportunities' => 'Szanse', 'threats' => 'Zagrożenia'] as $q => $ql)
                  <x-bstorm.field :id="$id . '-' . $q" :name="$f . '[' . $q . ']'" :label="$ql . ' (jedna w linii)'" type="textarea" rows="3">{{ $val($i, $q, $lines($block['quadrants'][$q] ?? [])) }}</x-bstorm.field>
                @endforeach
                @break
              @case('journey')
                @php $stages = array_merge($block['stages'], [['name' => '', 'actions' => [], 'barriers' => [], 'opportunities' => []]]); @endphp
                <div class="flex flex-col gap-4 md:col-span-2">
                  @foreach ($stages as $j => $stage)
                    @php $sp = $posted !== null ? ($pb[$i]['stages'][$j] ?? []) : null; $sf = $f . '[stages][' . $j . ']'; @endphp
                    <fieldset class="min-w-0 rounded-lg border border-bs-border p-3">
                      <legend class="px-1 text-sm font-medium">{{ $stage['name'] === '' ? 'Nowy etap (opcjonalnie)' : 'Etap ' . ($j + 1) }}</legend>
                      <div class="grid gap-3 md:grid-cols-2">
                        <x-bstorm.field :id="$id . '-s' . $j . '-name'" :name="$sf . '[name]'" label="Nazwa etapu" maxlength="120" :value="$sp['name'] ?? $stage['name']" hint="Pusta nazwa usuwa etap." />
                        <x-bstorm.field :id="$id . '-s' . $j . '-emotion'" :name="$sf . '[emotion]'" label="Emocja" type="select" :options="['' => '— bez oceny —'] + $B::EMOTIONS" :selected="$sp['emotion'] ?? ($stage['emotion'] ?? '')" />
                        @foreach (['actions' => 'Działania', 'barriers' => 'Bariery', 'opportunities' => 'Szanse'] as $sf2 => $sl)
                          <x-bstorm.field :id="$id . '-s' . $j . '-' . $sf2" :name="$sf . '[' . $sf2 . ']'" :label="$sl . ' (jedna w linii)'" type="textarea" rows="2">{{ $sp[$sf2] ?? $lines($stage[$sf2] ?? []) }}</x-bstorm.field>
                        @endforeach
                      </div>
                    </fieldset>
                  @endforeach
                </div>
                @break
              @case('ia')
                <div class="md:col-span-2"><x-bstorm.field :id="$id . '-tree'" :name="$f . '[tree]'" label="Drzewo (wcięcie 2 spacje = poziom, maks. 3 poziomy)" type="textarea" rows="8" class="font-mono" required>{{ $val($i, 'tree', $treeText($block['tree'])) }}</x-bstorm.field></div>
                @break
              @case('recommendation')
                <x-bstorm.field :id="$id . '-priority'" :name="$f . '[priority]'" label="Priorytet" type="select" :options="['' => '— wybierz —'] + $B::PRIORITIES" :selected="$val($i, 'priority', $block['priority'])" required />
                <div class="md:col-span-2"><x-bstorm.field :id="$id . '-rationale'" :name="$f . '[rationale]'" label="Uzasadnienie" type="textarea" rows="3" maxlength="1000" required>{{ $val($i, 'rationale', $block['rationale']) }}</x-bstorm.field></div>
                <div class="md:col-span-2"><x-bstorm.field :id="$id . '-metric'" :name="$f . '[metric]'" label="Cel pomiaru" maxlength="300" required :value="$val($i, 'metric', $block['metric'])" /></div>
                @break
              @case('kpi')
                <div class="md:col-span-2"><x-bstorm.field :id="$id . '-kpis'" :name="$f . '[kpis]'" label="KPI (jeden w linii): metryka | jednostka | okres | baseline | cel | założenie | wartość rzeczywista | źródło wartości" type="textarea" rows="5" class="font-mono" required
                  hint="Okres: miesięcznie, kwartalnie, rocznie albo na czas kampanii. Pusty baseline = brak danych (nie zero); baseline tylko z faktem w bazie wiedzy. Wartość rzeczywista tylko z opisem źródła pomiaru.">{{ $val($i, 'kpis', $lines(array_map(fn ($r) => implode(' | ', [$r['metric'], $r['unit'], $B::PERIODS[$r['period']] ?? $r['period'], $B::number($r['baseline']), $B::number($r['target']), $r['assumption'], $B::number($r['actual'] ?? null), $r['actual_source'] ?? '']), $block['kpis']))) }}</x-bstorm.field></div>
                @break
              @case('budget')
                <x-bstorm.field :id="$id . '-currency'" :name="$f . '[currency]'" label="Waluta" type="select" :options="['' => '— wybierz —'] + $B::CURRENCIES" :selected="$val($i, 'currency', $block['currency'])" required />
                <x-bstorm.field :id="$id . '-period'" :name="$f . '[period]'" label="Okres budżetu" type="select" :options="['' => '— wybierz —'] + $B::PERIODS" :selected="$val($i, 'period', $block['period'])" required />
                <div class="md:col-span-2"><x-bstorm.field :id="$id . '-scenarios'" :name="$f . '[scenarios]'" label="Scenariusze (jeden w linii): nazwa | kwota | założenie; założenie | pozycja = kwota; pozycja = kwota" type="textarea" rows="4" class="font-mono" required
                  hint="Każdy scenariusz wymaga kwoty większej od zera i co najmniej jednego założenia. Budżet to prognoza, nie gwarancja wyniku.">{{ $val($i, 'scenarios', $lines(array_map(fn ($sc) => implode(' | ', [$sc['name'], $B::money($sc['amount']), implode('; ', $sc['assumptions']), implode('; ', array_map(fn ($it) => $it['label'] . ' = ' . $B::money($it['amount']), $sc['items'] ?? []))]), $block['scenarios']))) }}</x-bstorm.field></div>
                @break
              @case('funnel')
                @foreach ($B::FUNNEL as $stageKey => $stageLabel)
                  @php $st = $block['funnel'][$stageKey] ?? []; $sp = $pb[$i]['funnel'][$stageKey] ?? null; $sf = $f . '[funnel][' . $stageKey . ']'; @endphp
                  <fieldset class="min-w-0 rounded-lg border border-bs-border p-3 md:col-span-2">
                    <legend class="px-1 text-sm font-semibold">{{ $stageLabel }}</legend>
                    <div class="grid gap-3 md:grid-cols-2">
                      <div class="md:col-span-2"><x-bstorm.field :id="$id . '-' . $stageKey . '-goal'" :name="$sf . '[goal]'" label="Cel etapu" maxlength="300" required :value="$sp['goal'] ?? ($st['goal'] ?? '')" /></div>
                      @foreach (['channels' => 'Kanały', 'content' => 'Treści', 'kpis' => 'Mierniki'] as $ff => $fl)
                        <x-bstorm.field :id="$id . '-' . $stageKey . '-' . $ff" :name="$sf . '[' . $ff . ']'" :label="$fl . ' (jeden w linii)'" type="textarea" rows="2">{{ $sp[$ff] ?? $lines($st[$ff] ?? []) }}</x-bstorm.field>
                      @endforeach
                    </div>
                  </fieldset>
                @endforeach
                @break
              @case('campaign')
              @case('channel')
                @php $single = $t === 'campaign' ? ['objective' => 'Cel kampanii', 'audience' => 'Odbiorcy', 'timing' => 'Okres', 'message' => 'Komunikat'] : ['role' => 'Rola kanału', 'cadence' => 'Częstotliwość']; @endphp
                @foreach ($single as $sfield => $slabel)
                  <x-bstorm.field :id="$id . '-' . $sfield" :name="$f . '[' . $sfield . ']'" :label="$slabel" maxlength="500" :required="in_array($sfield, ['objective', 'timing', 'role'], true)" :value="$val($i, $sfield, $block[$sfield] ?? '')" />
                @endforeach
                @php $listField = $t === 'campaign' ? 'channels' : 'content'; @endphp
                <x-bstorm.field :id="$id . '-' . $listField" :name="$f . '[' . $listField . ']'" :label="($t === 'campaign' ? 'Kanały' : 'Treści') . ' (jeden w linii)'" type="textarea" rows="3" :required="$t === 'campaign'">{{ $val($i, $listField, $lines($block[$listField] ?? [])) }}</x-bstorm.field>
                <x-bstorm.field :id="$id . '-assumptions'" :name="$f . '[assumptions]'" label="Założenia (jedno w linii)" type="textarea" rows="3" required hint="Propozycja bez założeń zostanie odrzucona.">{{ $val($i, 'assumptions', $lines($block['assumptions'] ?? [])) }}</x-bstorm.field>
                @break
            @endswitch
            <label class="inline-flex min-h-11 items-center gap-2 md:col-span-2">
              <input type="checkbox" name="{{ $f }}[delete]" value="1" @checked(! empty($pb[$i]['delete']))>
              <span>Usuń blok</span>
            </label>
          </div>
        </fieldset>
      @endforeach

      <x-bstorm.card title="Dodaj blok tekstowy (opcjonalnie)">
        <div class="grid gap-4 md:grid-cols-2">
          <x-bstorm.field id="new-title" name="new_title" label="Tytuł" maxlength="190" :value="$posted['new_title'] ?? ''" />
          <div class="md:col-span-2"><x-bstorm.field id="new-text" name="new_text" label="Treść" type="textarea" rows="4" maxlength="4000" hint="Blok bez odwołań do wiedzy zostanie oznaczony jako założenie." :error="$formErrors['new_text'] ?? null">{{ $posted['new_text'] ?? '' }}</x-bstorm.field></div>
        </div>
      </x-bstorm.card>

      @if ($dependencies)
        <x-bstorm.card title="Wiedza, na której opiera się sekcja">
          <ul class="flex flex-col gap-1 text-sm">
            @foreach ($dependencies as $dep)
              <li class="break-words"><a href="{{ $projectBase }}/wiedza/{{ $dep['item_uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $dep['title'] }}</a> · rewizja {{ $dep['revision_no'] }} · {{ \App\Brainstormer\Knowledge\Catalog::TYPES[$dep['type']] ?? $dep['type'] }}@if ($dep['newer']) · <span class="text-bs-warning">istnieje nowsza zatwierdzona rewizja</span>@endif</li>
            @endforeach
          </ul>
        </x-bstorm.card>
      @endif

      <div class="flex flex-wrap gap-3">
        <x-bstorm.button type="submit">Zapisz jako nową rewizję</x-bstorm.button>
        <x-bstorm.button :href="$docBase . '#s-' . $section['key']" variant="secondary">Anuluj</x-bstorm.button>
      </div>
    </form>
  @endif
@endsection
