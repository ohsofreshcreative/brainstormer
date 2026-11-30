@extends('brainstormer.layouts.app')

@section('title', 'Edycja propozycji syntezy · ' . $project['name'])

@php
  $runBase = $synthesisBase . '/' . $run['uuid'];
  $kind = $proposal['kind'];
  $open = in_array($proposal['status'], ['pending', 'conflict'], true);
  $selectedRefs = array_flip($values['refs'] ?? []);
  $refError = $formErrors['refs'] ?? null;
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4"><a href="{{ $runBase }}#p-{{ $proposal['uuid'] }}" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Przegląd syntezy</a></p>
  <h2 class="mb-2 text-xl font-semibold">Edycja propozycji #{{ $proposal['position'] }} · {{ $catalog['kinds'][$kind] }}</h2>
  <p class="mb-6 max-w-3xl text-bs-muted">Zmieniasz propozycję, nie wiedzę ani odpowiedź Discovery. Oryginał propozycji zostaje zachowany. Do wiedzy trafi dopiero po akceptacji.@if ($kind === 'contradiction') Sprzeczność pozostaje jawna: typ „Brak” i odwołania do obu odpowiedzi nie podlegają zmianie.@endif</p>

  @if (! $open)
    <x-bstorm.state type="empty" title="Propozycja rozstrzygnięta">Ta propozycja ma status „{{ $catalog['statuses'][$proposal['status']] ?? $proposal['status'] }}” — nie można jej już edytować.</x-bstorm.state>
  @else
    <form method="post" action="{{ $runBase }}/{{ $proposal['uuid'] }}" class="flex max-w-3xl flex-col gap-5">
      <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
      <input type="hidden" name="version" value="{{ $proposal['version'] }}">

      @if ($kind === 'insight' || $kind === 'gap')
        <x-bstorm.field id="sp-type" name="type" label="Typ wpisu" type="select" :options="$catalog['types']" :selected="$values['type']"
          hint="Fakt wymaga źródła będącego dowodem (odpowiedź, fragment materiału, notatka). Pytanie bez odpowiedzi nie jest dowodem." :error="$formErrors['type'] ?? null" />
      @endif
      @if ($kind !== 'followup')
        <x-bstorm.field id="sp-category" name="category" label="Obszar wiedzy" type="select" :options="$catalog['categories']" :selected="$values['category']" />
      @endif
      <x-bstorm.field id="sp-title" name="title" :label="$kind === 'followup' ? 'Pytanie uzupełniające' : 'Tytuł'" maxlength="190" required :value="$values['title']" :error="$formErrors['title'] ?? null" />
      @if ($kind !== 'followup')
        <x-bstorm.field id="sp-body" name="body" label="Treść" type="textarea" rows="6" required :error="$formErrors['body'] ?? null">{{ $values['body'] }}</x-bstorm.field>
      @endif

      @if ($kind === 'insight' || $kind === 'gap')
        <div class="flex min-w-0 flex-col gap-1.5">
          <input type="hidden" name="refs_present" value="1">
          <label for="sp-refs" class="font-medium">Źródła</label>
          <select id="sp-refs" name="refs[]" multiple size="8" aria-describedby="sp-refs-hint{{ $refError ? ' sp-refs-error' : '' }}" @if ($refError) aria-invalid="true" @endif
            class="w-full rounded-lg border bg-bs-surface px-3 py-2 {{ $refError ? 'border-bs-danger' : 'border-bs-border-strong' }}">
            @foreach ($refOptions as $group => $options)
              @if ($options)
                <optgroup label="{{ $group }}">
                  @foreach ($options as $token => $label)
                    <option value="{{ $token }}" @selected(isset($selectedRefs[$token]))>{{ $label }}</option>
                  @endforeach
                </optgroup>
              @endif
            @endforeach
          </select>
          <p id="sp-refs-hint" class="text-sm text-bs-muted">Możesz usunąć źródło albo dodać fragment materiału lub notatkę (Ctrl/⌘ + klik; klawiaturą: strzałki i Spacja z Ctrl/⌘). Źródła spoza projektu są odrzucane.</p>
          @if ($refError)<p id="sp-refs-error" class="text-sm font-medium text-bs-danger">{{ $refError }}</p>@endif
        </div>
      @endif

      <div class="flex flex-wrap gap-3">
        <x-bstorm.button type="submit">Zapisz propozycję</x-bstorm.button>
        <x-bstorm.button :href="$runBase . '#p-' . $proposal['uuid']" variant="secondary">Anuluj</x-bstorm.button>
      </div>
    </form>
  @endif
@endsection
