@extends('brainstormer.layouts.app')

@section('title', 'Postęp')

@section('content')
  <x-bstorm.page-header title="Postęp realizacji 00–13">
    <x-slot:meta>
      <span class="text-sm text-bs-muted">
        @if ($lastImport)
          Ostatni import: {{ get_date_from_gmt($lastImport['created_at'], 'Y-m-d H:i') }}
        @else
          Raporty nie zostały jeszcze zaimportowane
        @endif
      </span>
    </x-slot:meta>
    <x-slot:actions>
      <x-bstorm.button variant="secondary" data-bs-progress-refresh data-endpoint="{{ $progressEndpoint }}">Sprawdź aktualność</x-bstorm.button>
      @if ($canManage)
        <form method="post" action="{{ $progressUrl }}">
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce('bstorm_progress_import') }}">
          <x-bstorm.button type="submit">Importuj raporty</x-bstorm.button>
        </form>
      @endif
    </x-slot:actions>
  </x-bstorm.page-header>

  <p class="mb-4 max-w-3xl text-bs-muted">
    Status etapu pochodzi wyłącznie z zaimportowanego raportu <code>STAGE-XX.json</code>.
    Brak raportu oznacza „Oczekuje”, raport uszkodzony lub niespójny — „Raport niepoprawny”.
  </p>

  <p data-bs-progress-status aria-live="polite" class="mb-4 min-h-6 text-sm data-[state=error]:font-semibold data-[state=error]:text-bs-danger data-[state=stale]:text-bs-warning data-[state=ok]:text-bs-success"></p>

  @if ($importResult === 'ok')
    <x-bstorm.state type="partial" title="Import raportów zakończony" class="mb-4" live>Stan poniżej pochodzi z właśnie zaimportowanych plików.</x-bstorm.state>
  @elseif ($importResult === 'error')
    <x-bstorm.state type="error" title="Import raportów nie powiódł się" class="mb-4" live>Stan sprzed importu pozostał bez zmian.</x-bstorm.state>
  @endif

  @if (! $lastImport)
    <x-bstorm.state type="empty" title="Brak zaimportowanych raportów" class="mb-4">Wszystkie etapy oczekują, dopóki operator nie zaimportuje raportów.</x-bstorm.state>
  @endif

  <ol class="bstorm-stages grid gap-4">
    @foreach ($stages as $stage)
      <li id="etap-{{ $stage['id'] }}" data-stage="{{ $stage['id'] }}" data-status="{{ $stage['status'] }}" class="min-w-0 bs-glass rounded-bs-card p-5">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <h2 class="min-w-0 break-words text-lg font-semibold">{{ $stage['id'] }} · {{ $stage['title'] }}</h2>
          <div class="flex flex-wrap gap-2">
            <x-bstorm.status :status="$stage['status']" :label="$stage['status_label']" />
            @if ($stage['stale'])
              <x-bstorm.status status="stale" label="Plik zmienił się od importu" />
            @endif
          </div>
        </div>

        <p class="mt-2 text-sm text-bs-muted">
          Zależności:
          @forelse ($stage['depends_on'] as $dep)
            <a href="#etap-{{ $dep['id'] }}" class="text-bs-link underline underline-offset-2">{{ $dep['id'] }}</a>
            ({{ $dep['satisfied'] ? 'ukończona' : 'nieukończona' }})@if (! $loop->last), @endif
          @empty
            brak
          @endforelse
          @if ($stage['deps_source'] === 'assumed')
            — kolejność domyślna, do potwierdzenia
          @endif
          @if ($stage['live_status'])
            · live: {{ $stage['live_status'] }}
          @endif
        </p>

        @if ($stage['report_file'])
          <p class="mt-2 text-sm">
            Raport <code>{{ $stage['report_file'] }}</code> ·
            kryteria PASS {{ $stage['criteria_counts']['PASS'] }} / FAIL {{ $stage['criteria_counts']['FAIL'] }} / NOT_RUN {{ $stage['criteria_counts']['NOT_RUN'] }} ·
            testy PASS {{ $stage['tests_counts']['PASS'] }} / FAIL {{ $stage['tests_counts']['FAIL'] }} / NOT_RUN {{ $stage['tests_counts']['NOT_RUN'] }}
          </p>
        @endif

        @if ($stage['summary'])
          <p class="mt-2 break-words">{{ $stage['summary'] }}</p>
        @endif

        @if ($stage['validation_errors'])
          <div role="alert" class="mt-3 rounded-lg bg-bs-danger-soft p-3 text-bs-danger">
            <p class="font-semibold">Błędy raportu</p>
            <ul class="list-disc pl-5">
              @foreach ($stage['validation_errors'] as $error)
                <li class="break-words">{{ $error }}</li>
              @endforeach
            </ul>
          </div>
        @endif

        @if ($stage['blockers'])
          <div class="mt-3">
            <p class="font-semibold">Blokery</p>
            <ul class="list-disc pl-5">
              @foreach ($stage['blockers'] as $blocker)
                <li class="break-words">[{{ $blocker['scope'] }}] {{ $blocker['reason'] }} — {{ $blocker['required_action'] }}</li>
              @endforeach
            </ul>
          </div>
        @endif

        @if ($stage['tests'])
          <details class="mt-3">
            <summary class="min-h-11 cursor-pointer py-2 font-medium">Testy ({{ count($stage['tests']) }})</summary>
            <ul class="list-disc pl-5 text-sm">
              @foreach ($stage['tests'] as $test)
                <li class="break-words">{{ $test['status'] }} · {{ $test['mode'] }} · {{ $test['name'] }}@if ($test['exit_code'] !== null) (exit {{ $test['exit_code'] }})@endif</li>
              @endforeach
            </ul>
          </details>
        @endif
      </li>
    @endforeach
  </ol>
@endsection
