@extends('brainstormer.layouts.app')

@section('title', 'Propozycje AI · ' . $project['name'])

@php
  $aiBase = $projectBase . '/ai';
  $kindOptions = array_map(fn ($k) => $k['label'], $kinds);
  $snapshotOptions = ['' => '— bez snapshotu (tylko materiały) —'] + collect($snapshots)->mapWithKeys(fn ($s) => [$s['uuid'] => $s['label'] . ' · ' . get_date_from_gmt($s['created_at'], 'Y-m-d H:i') . ' · wpisów: ' . $s['item_count']])->all();
  $sectionOptions = ['' => '— dotyczy tylko sekcji raportu —'];
  foreach ($sections as $kind => $list) {
    foreach ($list as $key => $label) {
      $sectionOptions[$key] = ($kind === 'section_ux' ? 'UX: ' : 'Marketing: ') . $label;
    }
  }
  $errorLabels = ['timeout' => 'limit czasu', 'rate_limited' => 'limit zapytań (429)', 'server' => 'błąd dostawcy', 'budget_exhausted' => 'budżet wyczerpany', 'unconfigured' => 'AI nieskonfigurowane',
    'invalid_json' => 'niepoprawny JSON', 'schema_invalid' => 'niezgodny schemat', 'output_too_large' => 'za duża odpowiedź', 'no_valid_items' => 'brak poprawnych elementów', 'cancelled' => 'anulowano', 'orphaned' => 'przerwany worker'];
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  @include('brainstormer.ai.partials.config', ['ai' => $ai])

  <div class="mt-6 grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <div class="flex min-w-0 flex-col gap-6">
      <x-bstorm.card title="Propozycje do przeglądu">
        <p class="mb-3 text-sm text-bs-muted">AI tworzy wyłącznie propozycje. Zastosowanie wymaga Twojej decyzji i kontroli wersji; nic nie jest zatwierdzane ani publikowane automatycznie.</p>
        @if ($pending)
          <ul class="flex flex-col divide-y divide-bs-border">
            @foreach ($pending as $p)
              <li class="flex min-w-0 flex-wrap items-center justify-between gap-2 py-3">
                <div class="min-w-0">
                  <a href="{{ $aiBase }}/propozycje/{{ $p['uuid'] }}" class="break-words font-medium text-bs-link underline underline-offset-2">{{ $p['payload_data']['title'] ?? $p['payload_data']['text'] ?? 'Propozycja' }}</a>
                  <p class="break-words text-sm text-bs-muted">{{ $kinds[$p['kind']]['label'] ?? $p['kind'] }} · {{ $p['prompt_id'] }}@v{{ $p['prompt_version'] }}@if ($p['evidence'] === 'none') · <span class="text-bs-warning">⚠ brak evidence</span>@endif @if (in_array('possible_injection', $p['flag_list'], true)) · <span class="text-bs-danger">⚠ podejrzana treść</span>@endif</p>
                </div>
                <x-bstorm.status :status="$p['mode']" />
              </li>
            @endforeach
          </ul>
        @else
          <x-bstorm.state type="empty" title="Brak propozycji do przeglądu">Zlecone generowania pojawią się tutaj po zakończeniu joba. Zaakceptowano: {{ $proposalCounts['accepted'] ?? 0 }}, odrzucono: {{ $proposalCounts['rejected'] ?? 0 }}, konflikty: {{ $proposalCounts['conflict'] ?? 0 }}.</x-bstorm.state>
        @endif
      </x-bstorm.card>

      <x-bstorm.card title="Przebiegi generowania">
        @if ($runs)
          <div class="overflow-x-auto">
            <table class="w-full min-w-[36rem] text-left text-sm">
              <caption class="sr-only">Przebiegi generowania — status z trwałej kolejki jobów</caption>
              <thead class="text-bs-muted"><tr><th scope="col" class="py-2 pr-3 font-medium">Generator</th><th scope="col" class="py-2 pr-3 font-medium">Tryb</th><th scope="col" class="py-2 pr-3 font-medium">Status</th><th scope="col" class="py-2 font-medium">Zlecono</th></tr></thead>
              <tbody class="divide-y divide-bs-border">
                @foreach ($runs as $run)
                  <tr>
                    <td class="py-2 pr-3"><a href="{{ $aiBase }}/{{ $run['uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $kinds[$run['kind']]['label'] ?? $run['kind'] }}</a>
                      <span class="block break-words text-bs-muted">{{ $run['prompt_id'] }}@v{{ $run['prompt_version'] }}@if ($run['proposal_count']) · propozycji: {{ $run['proposal_count'] }}@endif</span></td>
                    <td class="py-2 pr-3"><x-bstorm.status :status="$run['mode']" :label="strtoupper($run['mode'])" /></td>
                    <td class="py-2 pr-3"><x-bstorm.status :status="$run['job_status']" />
                      @if ($run['error_code'] && $run['job_status'] !== 'succeeded')<span class="block text-bs-muted">{{ $errorLabels[$run['error_code']] ?? $run['error_code'] }}</span>@endif</td>
                    <td class="py-2">{{ get_date_from_gmt($run['created_at'], 'Y-m-d H:i') }}<span class="block text-bs-muted">{{ $run['author'] }}</span></td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        @else
          <x-bstorm.state type="empty" title="Brak przebiegów">Nie zlecono jeszcze generowania w tym projekcie.</x-bstorm.state>
        @endif
      </x-bstorm.card>
    </div>

    <div class="flex min-w-0 flex-col gap-6">
      @if ($canEdit && in_array($ai['state'], ['fixture', 'live'], true))
        <x-bstorm.card title="Zleć generowanie">
          @if (! empty($formErrors['form']))
            <x-bstorm.state type="error" title="Nie zlecono generowania" class="mb-4" live>{{ $formErrors['form'] }}</x-bstorm.state>
          @endif
          <form method="post" class="flex flex-col gap-4">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="request_token" value="{{ $requestToken }}">
            <x-bstorm.field id="ai-kind" name="kind" label="Generator" type="select" :options="$kindOptions" :selected="$old['kind']" :error="$formErrors['kind'] ?? null" />
            <x-bstorm.field id="ai-snapshot" name="snapshot" label="Snapshot zatwierdzonej wiedzy" type="select" :options="$snapshotOptions" :selected="$old['snapshot']" :error="$formErrors['snapshot'] ?? null"
              hint="Kontekst zawiera tylko rewizje zatwierdzone w snapshotcie. Wymagany dla sekcji raportów." />
            <x-bstorm.field id="ai-section" name="section" label="Sekcja raportu" type="select" :options="$sectionOptions" :selected="$old['section']" :error="$formErrors['section'] ?? null"
              hint="Tylko dla generatorów sekcji UX / Marketing." />
            <p class="text-sm text-bs-muted">Materiały dopuszczone do AI: <strong class="text-bs-text">{{ $aiSources }}</strong>. Zgodę nadajesz na stronie materiału; pozostałe materiały nie trafiają do kontekstu.</p>
            @if ($ai['state'] === 'fixture')
              <p class="text-sm text-bs-muted">Tryb testowy: odpowiedź będzie syntetyczna i oznaczona FIXTURE — nie pochodzi od modelu.</p>
            @endif
            <div><x-bstorm.button type="submit">Zleć generowanie</x-bstorm.button></div>
          </form>
        </x-bstorm.card>
      @elseif ($canEdit)
        <x-bstorm.card title="Zleć generowanie">
          <x-bstorm.button unavailable="Generowanie jest niedostępne, dopóki konfiguracja serwera nie zostanie uzupełniona.">Zleć generowanie</x-bstorm.button>
        </x-bstorm.card>
      @else
        <x-bstorm.card title="Tryb odczytu"><p class="text-sm text-bs-muted">Masz dostęp tylko do odczytu — zlecanie i decyzje wymagają roli edytora.</p></x-bstorm.card>
      @endif
    </div>
  </div>
@endsection
