@extends('brainstormer.layouts.app')

@section('title', 'Duplikuj sesję · ' . $session['title'])

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.discovery.partials.session-nav', ['sessionTab' => 'przygotowanie'])

  <x-bstorm.card title="Duplikuj sesję">
    <p class="mb-4 text-bs-muted">
      Kopia dostaje nowe identyfikatory sesji, sekcji i pytań ({{ $questionCount }} pytań, każde jako wersja 1 z odnośnikiem do oryginału).
      Zestaw kopii wymaga ponownego zatwierdzenia. Oryginał pozostaje bez zmian.
    </p>
    <form method="post" class="flex flex-col gap-4" novalidate>
      <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
      <x-bstorm.field id="dup-title" name="title" label="Nazwa nowej sesji" required maxlength="190" :value="$old['title']" :error="$formErrors['title'] ?? null" />
      <fieldset class="min-w-0 rounded-lg border border-bs-border p-4">
        <legend class="px-1 font-medium">Odpowiedzi</legend>
        <label class="flex items-start gap-3">
          <input type="checkbox" name="copy_answers" value="1" class="mt-1 size-5 shrink-0" aria-describedby="dup-answers-hint" @checked($old['copy_answers'] === '1')>
          <span>Skopiuj także bieżące odpowiedzi ({{ $answerCount }})</span>
        </label>
        <p id="dup-answers-hint" class="mt-2 text-sm text-bs-muted">
          Domyślnie kopia nie zawiera odpowiedzi. Zaznacz tylko świadomie — np. gdy kontynuujesz ten sam warsztat. Skopiowane odpowiedzi dostaną nowe identyfikatory,
          źródło „Skopiowano z innej sesji” i odnośnik do oryginału; ich autorem będzie osoba kopiująca.
        </p>
      </fieldset>
      <div class="flex flex-wrap gap-3">
        <x-bstorm.button type="submit">Utwórz kopię</x-bstorm.button>
        <x-bstorm.button variant="secondary" :href="$projectBase . '/discovery/' . $session['uuid']">Anuluj</x-bstorm.button>
      </div>
    </form>
  </x-bstorm.card>
@endsection
