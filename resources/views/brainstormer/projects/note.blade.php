@extends('brainstormer.layouts.app')

@section('title', 'Notatka · ' . $project['name'])

@section('content')
  @include('brainstormer.projects.partials.header')

  @if (! empty($conflictCurrent))
    <x-bstorm.state type="stale" title="Notatka zmieniła się w międzyczasie" class="mb-6">
      Zapisana wersja: <strong class="break-words">{{ $conflictCurrent['title'] }}</strong>
      <div class="mt-2 whitespace-pre-line break-words text-bs-text">{{ $conflictCurrent['body'] }}</div>
      Formularz poniżej zawiera Twoją niezapisaną wersję; zapis nadpisze wersję zapisaną.
    </x-bstorm.state>
  @endif

  <x-bstorm.card title="Edycja notatki">
    <form method="post" class="flex flex-col gap-4" novalidate>
      <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
      <input type="hidden" name="lock_version" value="{{ $note['lock_version'] }}">
      <x-bstorm.field id="note-title" name="title" label="Tytuł" required maxlength="190" :value="$old['title'] ?? $note['title']" :error="$formErrors['title'] ?? null" />
      <x-bstorm.field id="note-body" name="body" label="Treść" type="textarea" rows="10" required :error="$formErrors['body'] ?? null">{{ $old['body'] ?? $note['body'] }}</x-bstorm.field>
      <div class="flex flex-wrap gap-3">
        <x-bstorm.button type="submit">Zapisz</x-bstorm.button>
        <x-bstorm.button variant="secondary" :href="$projectBase . '/notatki'">Anuluj</x-bstorm.button>
      </div>
    </form>

    <form method="post" class="mt-6 border-t border-bs-border pt-4">
      <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
      <input type="hidden" name="do" value="delete">
      <label class="mb-3 inline-flex min-h-11 items-center gap-2"><input type="checkbox" required class="size-5 accent-bs-danger"> Potwierdzam usunięcie notatki</label>
      <div><x-bstorm.button type="submit" variant="danger">Usuń notatkę</x-bstorm.button></div>
    </form>
  </x-bstorm.card>
@endsection
