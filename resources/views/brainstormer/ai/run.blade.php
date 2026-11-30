@extends('brainstormer.layouts.app')

@section('title', $kindLabel . ' · Propozycje AI · ' . $project['name'])

@php
  $aiBase = $projectBase . '/ai';
  $active = in_array($run['job_status'], ['queued', 'running'], true);
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4"><a href="{{ $aiBase }}" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Propozycje AI</a></p>

  <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
    <div class="min-w-0">
      <h2 class="break-words text-xl font-bold">{{ $kindLabel }}</h2>
      <p class="mt-1 text-sm text-bs-muted">Zlecił(a) {{ $run['author'] }} · {{ get_date_from_gmt($run['created_at'], 'Y-m-d H:i') }}</p>
    </div>
    <div class="flex flex-wrap gap-2"><x-bstorm.status :status="$run['mode']" /><x-bstorm.status :status="$run['job_status']" /></div>
  </div>

  @if ($active)
    <x-bstorm.state type="loading" title="Generowanie w tle" class="mb-6">
      Próba {{ max(1, (int) $run['attempts']) }} z {{ $run['max_attempts'] }}@if ($run['job_status'] === 'queued' && $run['attempts'] > 0) — ponowienie zaplanowane na {{ get_date_from_gmt($run['available_at'], 'H:i:s') }} ({{ $run['job_error_message'] }})@endif.
      Status pochodzi z bazy — odśwież stronę, aby zobaczyć wynik.
      @if ($canEdit)
        <x-slot:actions>
          <form method="post">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="do" value="cancel">
            <x-bstorm.button type="submit" variant="secondary" size="sm">Anuluj generowanie</x-bstorm.button>
          </form>
        </x-slot:actions>
      @endif
    </x-bstorm.state>
  @elseif (in_array($run['job_status'], ['failed', 'cancelled'], true))
    <x-bstorm.state :type="$run['job_status'] === 'failed' ? 'error' : 'empty'" :title="$run['job_status'] === 'failed' ? 'Generowanie nie powiodło się' : 'Generowanie anulowane'" class="mb-6">
      {{ $run['error_message'] ?? $run['job_error_message'] ?? '—' }}
      @if (in_array($run['error_code'], ['invalid_json', 'schema_invalid', 'output_too_large', 'no_valid_items'], true))
        <span class="mt-1 block">Odpowiedź została odrzucona przez walidację — nie zapisano żadnej propozycji.</span>
      @endif
      @if ($canEdit)
        <x-slot:actions>
          <form method="post">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="do" value="retry">
            <x-bstorm.button type="submit" variant="secondary" size="sm">Ponów (ten sam przebieg)</x-bstorm.button>
          </form>
        </x-slot:actions>
      @endif
    </x-bstorm.state>
  @endif

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <x-bstorm.card title="Propozycje">
      @if ($run['error_message'] && $run['job_status'] === 'succeeded')
        <p class="mb-3 text-sm text-bs-warning">⚠ {{ $run['error_message'] }}</p>
      @endif
      @if ($proposals)
        <ul class="flex flex-col divide-y divide-bs-border">
          @foreach ($proposals as $p)
            <li class="flex min-w-0 flex-wrap items-center justify-between gap-2 py-3">
              <a href="{{ $aiBase }}/propozycje/{{ $p['uuid'] }}" class="min-w-0 break-words font-medium text-bs-link underline underline-offset-2">{{ $p['position'] }}. {{ $p['payload_data']['title'] ?? $p['payload_data']['text'] ?? 'Propozycja' }}</a>
              <x-bstorm.status :status="$p['status']" />
            </li>
          @endforeach
        </ul>
      @elseif ($active)
        <x-bstorm.state type="loading" title="Oczekiwanie na wynik">Propozycje pojawią się po zakończeniu joba.</x-bstorm.state>
      @else
        <x-bstorm.state type="empty" title="Brak propozycji">Ten przebieg nie zapisał propozycji.</x-bstorm.state>
      @endif
    </x-bstorm.card>

    <x-bstorm.card title="Wersja wejścia">
      <dl class="grid gap-x-3 gap-y-1 text-sm sm:grid-cols-[auto_minmax(0,1fr)] sm:gap-y-2">
        <dt class="text-bs-muted">Prompt</dt><dd class="break-all">{{ $run['prompt_id'] }} v{{ $run['prompt_version'] }} · {{ substr($run['prompt_hash'], 0, 12) }}…</dd>
        <dt class="text-bs-muted">Schemat</dt><dd class="break-all">{{ $run['schema_version'] }}</dd>
        <dt class="text-bs-muted">Hash wejścia</dt><dd class="break-all">{{ substr($run['input_hash'], 0, 16) }}…</dd>
        <dt class="text-bs-muted">Snapshot</dt><dd class="break-words">{{ $run['snapshot_label'] ?? '— (tylko materiały)' }}</dd>
        <dt class="text-bs-muted">Kontekst</dt><dd class="break-words">elementów {{ $run['meta']['items'] ?? 0 }} (wiedza {{ $run['meta']['knowledge'] ?? 0 }})@if (! empty($run['meta']['omitted'])), pominięto {{ $run['meta']['omitted'] }} fragmentów (limit)@endif · ~{{ number_format_i18n($run['meta']['tokens_est'] ?? 0) }} tok.</dd>
        <dt class="text-bs-muted">Dostawca</dt><dd class="break-all">{{ $run['provider'] }} · {{ $run['model'] }}</dd>
        <dt class="text-bs-muted">Zużycie</dt><dd class="break-words">{{ number_format_i18n($run['input_tokens']) }} / {{ number_format_i18n($run['output_tokens']) }} tok. · {{ number_format_i18n($run['cost_micros'] / 1_000_000, 4) }} USD</dd>
        @if ($run['fixture_scenario'] && $run['fixture_scenario'] !== 'valid')
          <dt class="text-bs-muted">Scenariusz</dt><dd class="break-words">{{ $run['fixture_scenario'] }}</dd>
        @endif
      </dl>
    </x-bstorm.card>
  </div>
@endsection
