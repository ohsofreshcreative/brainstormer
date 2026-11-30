@extends('brainstormer.layouts.app')

@section('title', ($item ? 'Edycja wpisu' : 'Nowy wpis wiedzy') . ' · ' . $project['name'])

@php
  $refError = $formErrors['refs'] ?? null;
  $selectedRefs = array_flip($values['refs'] ?? []);
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4"><a href="{{ $item ? $knowledgeBase . '/' . $item['uuid'] : $knowledgeBase }}" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← {{ $item ? 'Wróć do wpisu' : 'Wszystkie wpisy' }}</a></p>

  @if (! empty($formErrors['form']))
    <x-bstorm.state type="error" title="Nie zapisano" class="mb-6" live>{{ $formErrors['form'] }}</x-bstorm.state>
  @endif

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
    <x-bstorm.card :title="$item ? 'Nowa rewizja: ' . $item['title'] : 'Nowy wpis wiedzy'">
      @if ($item)
        <p class="mb-4 text-sm text-bs-muted">Edytujesz rewizję {{ $item['revision_no'] }}. Zapis utworzy rewizję {{ $item['revision_no'] + 1 }} do przeglądu; poprzednie rewizje pozostają bez zmian.</p>
      @endif

      <form method="post" class="flex flex-col gap-4" novalidate>
        <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
        @if ($item)
          <input type="hidden" name="lock_version" value="{{ $item['lock_version'] }}">
          <input type="hidden" name="base_revision" value="{{ $item['revision_no'] }}">
        @endif

        <div class="grid gap-4 sm:grid-cols-2">
          <x-bstorm.field id="k-type" name="type" label="Typ" type="select" :options="$catalog['types']" :selected="$values['type']" :error="$formErrors['type'] ?? null" hint="Fakt wymaga źródła; hipoteza może go nie mieć." />
          <x-bstorm.field id="k-category" name="category" label="Kategoria" type="select" :options="$catalog['categories']" :selected="$values['category']" :error="$formErrors['category'] ?? null" />
        </div>

        <x-bstorm.field id="k-title" name="title" label="Tytuł" required maxlength="190" :value="$values['title']" :error="$formErrors['title'] ?? null" />
        <x-bstorm.field id="k-body" name="body" label="Treść" type="textarea" rows="6" required :error="$formErrors['body'] ?? null">{{ $values['body'] }}</x-bstorm.field>

        <div class="flex min-w-0 flex-col gap-1.5">
          <label for="k-refs" class="font-medium">Źródła (fragmenty materiałów i notatki)</label>
          @if ($refOptions)
            <select id="k-refs" name="refs[]" multiple size="8" aria-describedby="k-refs-hint{{ $refError ? ' k-refs-error' : '' }}" @if ($refError) aria-invalid="true" @endif
              class="w-full rounded-lg border bg-bs-surface px-2 py-2 text-bs-text {{ $refError ? 'border-bs-danger' : 'border-bs-border-strong' }}">
              @foreach ($refOptions as $group => $options)
                <optgroup label="{{ $group }}">
                  @foreach ($options as $token => $label)
                    <option value="{{ $token }}" @selected(isset($selectedRefs[$token]))>{{ $label }}</option>
                  @endforeach
                </optgroup>
              @endforeach
            </select>
            <p id="k-refs-hint" class="text-sm text-bs-muted">Wybierz jeden lub kilka (Ctrl/⌘ lub Shift + klik; klawiaturą: strzałki i Spacja z Ctrl/⌘). Brak źródła zostanie jawnie oznaczony jako „Brak evidence”.</p>
          @else
            <p id="k-refs-hint" class="rounded-lg border border-dashed border-bs-border-strong p-3 text-sm text-bs-muted">
              Projekt nie ma jeszcze odczytanych materiałów ani notatek. Wpis zostanie zapisany z oznaczeniem „Brak evidence” — fakt wymaga źródła, więc zapisz go jako hipotezę lub
              <a href="{{ $projectBase }}/notatki" class="text-bs-link underline underline-offset-2">dodaj notatkę</a>.
            </p>
          @endif
          @if ($refError)<p id="k-refs-error" class="text-sm font-medium text-bs-danger">{{ $refError }}</p>@endif
        </div>

        <x-bstorm.field id="k-evidence-note" name="evidence_note" label="Uwagi o evidence (opcjonalnie)" type="textarea" rows="2" maxlength="500" hint="Np. czego brakuje do potwierdzenia albo dlaczego źródło jest niepełne.">{{ $values['evidence_note'] }}</x-bstorm.field>

        <x-bstorm.field id="k-confidence" name="confidence" label="Ocena pewności" type="select" :options="$catalog['confidence']" :selected="$values['confidence']" hint="Subiektywna ocena autora. Nie jest dowodem i nie zastępuje przeglądu." />

        @if ($item)
          <x-bstorm.field id="k-change-note" name="change_note" label="Opis zmiany (opcjonalnie)" maxlength="500" :value="$values['change_note']" />
        @endif

        <div class="flex flex-wrap gap-3">
          <x-bstorm.button type="submit">{{ $item ? 'Zapisz nową rewizję' : 'Zapisz wpis' }}</x-bstorm.button>
          <x-bstorm.button variant="secondary" :href="$item ? $knowledgeBase . '/' . $item['uuid'] : $knowledgeBase">Anuluj</x-bstorm.button>
        </div>
      </form>
    </x-bstorm.card>

    <x-bstorm.card title="Typy wpisów" level="h2">
      <dl class="flex flex-col gap-3">
        @foreach ($catalog['types'] as $key => $label)
          <div><dt class="font-medium">{{ $label }}</dt><dd class="text-sm text-bs-muted">{{ $catalog['typeHints'][$key] }}</dd></div>
        @endforeach
      </dl>
      <p class="mt-4 text-sm text-bs-muted">Nowy wpis i każda rewizja mają status „Do przeglądu”. Raporty korzystają tylko z rewizji zatwierdzonych.</p>
    </x-bstorm.card>
  </div>
@endsection
