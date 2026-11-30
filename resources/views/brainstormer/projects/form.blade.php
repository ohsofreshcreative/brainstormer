@extends('brainstormer.layouts.app')

@section('title', $mode === 'create' ? 'Nowy projekt' : 'Edycja projektu')

@php
  $value = fn ($field) => array_key_exists($field, $old) ? $old[$field] : ($project[$field] ?? '');
@endphp

@section('content')
  @if ($mode === 'create')
    <x-bstorm.page-header title="Nowy projekt" eyebrow="Projekty" />
    @include('brainstormer.projects.partials.flash')
  @else
    @include('brainstormer.projects.partials.header')
  @endif

  @if (! empty($conflictCurrent))
    <x-bstorm.state type="stale" title="Aktualna zapisana wersja" class="mb-6">
      Poniżej formularz zawiera Twoje niezapisane zmiany. Zapisana wersja (wersja {{ $conflictCurrent['lock_version'] }}):
      <dl class="mt-3 grid gap-2 text-bs-text md:grid-cols-[10rem_minmax(0,1fr)]">
        <dt class="font-medium">Nazwa</dt><dd class="break-words">{{ $conflictCurrent['name'] }}</dd>
        <dt class="font-medium">Firma</dt><dd class="break-words">{{ $conflictCurrent['company'] ?: '—' }}</dd>
        <dt class="font-medium">Branża</dt><dd class="break-words">{{ $conflictCurrent['industry'] ?: '—' }}</dd>
        <dt class="font-medium">Brief</dt><dd class="whitespace-pre-line break-words">{{ $conflictCurrent['brief'] ?: '—' }}</dd>
      </dl>
      Zapisanie formularza nadpisze tę wersję Twoimi danymi.
    </x-bstorm.state>
  @endif

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,20rem)]">
    <x-bstorm.card :title="$mode === 'create' ? 'Dane projektu' : 'Edycja danych projektu'">
      <form method="post" action="{{ $action }}" class="flex flex-col gap-4" novalidate>
        <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
        @if ($mode === 'edit')
          <input type="hidden" name="lock_version" value="{{ $project['lock_version'] }}">
        @endif

        <x-bstorm.field id="project-name" name="name" label="Nazwa projektu (wymagana)" required maxlength="190" :value="$value('name')" :error="$formErrors['name'] ?? null" />
        <x-bstorm.field id="project-company" name="company" label="Firma (klient)" maxlength="190" :value="$value('company')" :error="$formErrors['company'] ?? null" />
        <x-bstorm.field id="project-industry" name="industry" label="Branża" maxlength="120" :value="$value('industry')" :error="$formErrors['industry'] ?? null" hint="Służy do filtrowania listy projektów." />

        <div class="flex flex-wrap gap-3">
          <x-bstorm.button type="submit">{{ $mode === 'create' ? 'Utwórz projekt' : 'Zapisz zmiany' }}</x-bstorm.button>
          <x-bstorm.button variant="secondary" :href="$mode === 'create' ? \App\Brainstormer\Support\Config::url('projekty') : $projectBase">Anuluj</x-bstorm.button>
        </div>
      </form>
    </x-bstorm.card>

    @if ($mode === 'edit' && $canManage)
      <x-bstorm.card title="Status projektu" class="self-start">
        @if ($project['status'] === 'active')
          <p class="mb-4 text-bs-muted">Archiwizacja blokuje zmiany w projekcie (dane pozostają do odczytu). Można ją cofnąć.</p>
          <form method="post" action="{{ $projectBase }}/status">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="status" value="archived">
            <x-bstorm.button type="submit" variant="secondary">Archiwizuj projekt</x-bstorm.button>
          </form>
        @else
          <p class="mb-4 text-bs-muted">Projekt jest zarchiwizowany.</p>
          <form method="post" action="{{ $projectBase }}/status">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="status" value="active">
            <x-bstorm.button type="submit">Przywróć projekt</x-bstorm.button>
          </form>
        @endif
      </x-bstorm.card>
    @endif
  </div>
@endsection
