@extends('brainstormer.layouts.app')

@section('title', 'Edycja sesji · ' . $session['title'])

@php
  $value = fn ($field) => array_key_exists($field, $old) ? $old[$field] : (string) $session[$field];
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.discovery.partials.session-nav', ['sessionTab' => 'przygotowanie'])

  @if ($conflictCurrent)
    <x-bstorm.state type="stale" title="Konflikt zapisu" class="mb-6">Porównaj aktualną wersję z Twoją (w formularzu) i zapisz ponownie.</x-bstorm.state>
  @endif

  @if ($conflictCurrent)
    <x-bstorm.card title="Aktualna wersja (zapisana przez inną osobę)" class="mb-6">
      <dl class="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-[auto_minmax(0,1fr)] sm:gap-y-2">
        <dt class="font-medium">Nazwa</dt><dd class="break-words">{{ $conflictCurrent['title'] }}</dd>
        <dt class="font-medium">Cel</dt><dd class="whitespace-pre-line break-words">{{ $conflictCurrent['goal'] ?: '—' }}</dd>
        <dt class="font-medium">Zakres</dt><dd class="whitespace-pre-line break-words">{{ $conflictCurrent['scope'] ?: '—' }}</dd>
        <dt class="font-medium">Agenda</dt><dd class="whitespace-pre-line break-words">{{ $conflictCurrent['agenda'] ?: '—' }}</dd>
      </dl>
      <p class="mt-3 text-sm text-bs-muted">Formularz poniżej zawiera Twoją niezapisaną wersję. Zapis zastąpi wersję aktualną — upewnij się, że uwzględnia oba zestawy zmian.</p>
    </x-bstorm.card>
  @endif

  <x-bstorm.card title="Dane sesji">
    <form method="post" class="flex flex-col gap-4" novalidate>
      <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
      <input type="hidden" name="lock_version" value="{{ $session['lock_version'] }}">
      <x-bstorm.field id="session-title" name="title" label="Nazwa sesji (wymagana)" required maxlength="190" :value="$value('title')" :error="$formErrors['title'] ?? null" />
      <x-bstorm.field id="session-goal" name="goal" label="Cel warsztatu" type="textarea" rows="3" :error="$formErrors['goal'] ?? null">{{ $value('goal') }}</x-bstorm.field>
      <x-bstorm.field id="session-scope" name="scope" label="Zakres" type="textarea" rows="3" :error="$formErrors['scope'] ?? null">{{ $value('scope') }}</x-bstorm.field>
      <x-bstorm.field id="session-agenda" name="agenda" label="Agenda" type="textarea" rows="5" :error="$formErrors['agenda'] ?? null">{{ $value('agenda') }}</x-bstorm.field>
      <div class="flex flex-wrap gap-3">
        <x-bstorm.button type="submit">Zapisz</x-bstorm.button>
        <x-bstorm.button variant="secondary" :href="$projectBase . '/discovery/' . $session['uuid']">Anuluj</x-bstorm.button>
      </div>
    </form>
  </x-bstorm.card>
@endsection
