@extends('brainstormer.layouts.app')

@section('title', 'Eksport PDF · ' . $doc['title'])

@php
  $docBase = $strategyBase . '/' . $doc['uuid'];
  $statusMap = ['queued' => 'queued', 'running' => 'running', 'succeeded' => 'succeeded', 'failed' => 'failed', 'cancelled' => 'cancelled', 'expired' => 'archived'];
  $active = collect($exports)->contains(fn ($e) => in_array($e['status'], ['queued', 'running'], true));
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4 text-sm"><a href="{{ $docBase }}" class="text-bs-link underline underline-offset-2">← {{ $doc['title'] }}</a> · <a href="{{ $docBase }}/edytor" class="text-bs-link underline underline-offset-2">Edytor plansz</a></p>

  <x-bstorm.page-header title="Eksport PDF" :eyebrow="$typeLabel" class="!mb-4">
    <x-slot:meta><span class="text-sm text-bs-muted">PDF powstaje z wybranej zapisanej rewizji: jedna widoczna plansza = jedna strona 16:9 (960×540 pt), font Inter, bez ukrytych plansz. Treść, która nie mieści się na planszy, blokuje eksport — nic nie jest ucinane ani zmniejszane. Plik jest prywatny i wygasa po {{ $retention }} dniach.</span></x-slot:meta>
  </x-bstorm.page-header>

  @if ($canEdit)
    <x-bstorm.card class="mb-6">
      <form method="post" action="{{ $exportBase }}" class="flex flex-wrap items-end gap-4" data-bs-export-form>
        <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
        <input type="hidden" name="request_token" value="{{ wp_generate_uuid4() }}">
        <div class="min-w-0 grow sm:max-w-md">
          <x-bstorm.field id="bs-export-revision" name="revision" label="Rewizja do eksportu" type="select" :selected="$selected"
            :options="collect($revisions)->mapWithKeys(fn ($r) => [$r['revision_no'] => 'r' . $r['revision_no'] . ((int) $r['revision_no'] === (int) $doc['revision_no'] ? ' (bieżąca)' : '') . ' · ' . get_date_from_gmt($r['created_at'], 'Y-m-d H:i') . ' · ' . mb_strimwidth((string) $r['change_note'], 0, 60, '…')])->all()"
            hint="Edycja dokumentu po zleceniu nie zmienia eksportu — snapshot rewizji i motywu jest zamrażany w chwili zlecenia."
            :error="$formErrors['revision'] ?? ($formErrors['form'] ?? null)" />
        </div>
        <x-bstorm.button type="submit">Eksportuj PDF</x-bstorm.button>
      </form>
    </x-bstorm.card>
  @else
    <x-bstorm.state type="forbidden" title="Tylko odczyt" class="mb-6">Możesz pobrać gotowe eksporty. Zlecenie nowego eksportu wymaga uprawnienia edycji.</x-bstorm.state>
  @endif

  <section aria-labelledby="bs-exports-title" @if ($active) data-bs-export-poll @endif>
    <h2 id="bs-exports-title" class="mb-3 text-lg font-semibold">Eksporty dokumentu</h2>

    @forelse ($exports as $e)
      @php($s = $e['state'])
      <article id="eksport-{{ $e['uuid'] }}" class="mb-3 min-w-0 bs-glass rounded-bs-card p-4" data-bs-export="{{ $e['uuid'] }}" data-bs-export-status="{{ $e['status'] }}" data-bs-export-state-url="{{ $exportBase }}/{{ $e['uuid'] }}/stan">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="font-semibold">Rewizja r{{ $e['revision_no'] }} <span class="font-normal text-bs-muted">· {{ get_date_from_gmt($e['created_at'], 'Y-m-d H:i') }}</span></p>
            <p class="text-sm text-bs-muted" data-bs-export-stage>
              @if (in_array($e['status'], ['queued', 'running'], true))
                Etap {{ $s['step'] }} z {{ $s['steps'] }}: {{ $s['stage_label'] }}@if ($s['attempts'] > 1) · próba {{ $s['attempts'] }} z {{ $s['max_attempts'] }}@endif
              @elseif ($e['status'] === 'succeeded')
                {{ $e['pages'] }} stron · {{ size_format((int) $e['bytes']) }} · wygasa {{ get_date_from_gmt($e['expires_at'], 'Y-m-d') }}
              @endif
            </p>
          </div>
          <x-bstorm.status :status="$statusMap[$e['status']] ?? 'pending'" :label="\App\Brainstormer\Export\ExportService::STATUS[$e['status']] ?? null" />
        </div>

        @if (in_array($e['status'], ['queued', 'running'], true))
          <progress class="mt-3 h-2 w-full" max="{{ $s['steps'] }}" value="{{ $s['step'] }}" aria-label="Postęp eksportu r{{ $e['revision_no'] }}: {{ $s['stage_label'] }}"></progress>
        @endif

        @if ($s['error'] && $e['status'] !== 'cancelled')
          <x-bstorm.state type="error" :title="'Eksport nie powstał (' . $s['error']['code'] . ')'" class="mt-3">
            {{ $s['error']['message'] }}
            @if (! empty($s['checks']['overflow']))
              <ul class="mt-2 list-disc pl-5">
                @foreach ($s['checks']['overflow'] as $o)
                  <li>Plansza {{ $o['no'] }} „{{ $o['title'] }}” — nadmiar {{ $o['px'] }} px · <a href="{{ $docBase }}/edytor?plansza={{ $o['page'] }}" class="text-bs-link underline underline-offset-2">otwórz w edytorze</a></li>
                @endforeach
              </ul>
            @endif
          </x-bstorm.state>
        @endif

        @if ($e['status'] === 'succeeded')
          <dl class="mt-3 grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
            <div class="min-w-0"><dt class="text-bs-muted">SHA-256</dt><dd class="break-all font-mono text-xs">{{ $e['sha256'] }}</dd></div>
            <div class="min-w-0"><dt class="text-bs-muted">Renderer i kontrola</dt><dd class="break-words">{{ $e['renderer'] }} · {{ implode(', ', $s['checks']['sizes'] ?? []) }} pt · fonty: {{ implode(', ', $s['checks']['fonts'] ?? []) }}</dd></div>
          </dl>
        @endif

        <div class="mt-3 flex flex-wrap gap-2">
          @if ($e['status'] === 'succeeded')
            <x-bstorm.button :href="$exportBase . '/' . $e['uuid'] . '/pobierz'" size="sm">Pobierz PDF</x-bstorm.button>
          @endif
          @if ($canEdit && in_array($e['status'], ['queued', 'running'], true))
            <form method="post" action="{{ $exportBase }}/{{ $e['uuid'] }}/anuluj">
              <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
              <x-bstorm.button type="submit" variant="secondary" size="sm">Anuluj</x-bstorm.button>
            </form>
          @endif
          @if ($canEdit && in_array($e['status'], ['failed', 'cancelled'], true))
            <form method="post" action="{{ $exportBase }}/{{ $e['uuid'] }}/ponow">
              <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
              <x-bstorm.button type="submit" variant="secondary" size="sm">Ponów</x-bstorm.button>
            </form>
          @endif
        </div>
      </article>
    @empty
      <x-bstorm.state type="empty" title="Brak eksportów">Wybierz rewizję i zleć eksport PDF.</x-bstorm.state>
    @endforelse
  </section>
@endsection
