@extends('brainstormer.layouts.app')

@section('title', 'Notatki · ' . $project['name'])

@section('content')
  @include('brainstormer.projects.partials.header')

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <section aria-labelledby="notes-heading" class="min-w-0">
      <h2 id="notes-heading" class="mb-3 text-lg font-semibold">Notatki ({{ count($notes) }})</h2>
      @if ($notes)
        <ul class="flex flex-col gap-4">
          @foreach ($notes as $note)
            <li>
              <x-bstorm.card :title="$note['title']" level="h3">
                <div class="line-clamp-6 whitespace-pre-line break-words">{{ $note['body'] }}</div>
                <p class="mt-3 flex flex-wrap items-center gap-3 text-sm text-bs-muted">
                  <span>{{ $note['author'] }} · {{ get_date_from_gmt($note['updated_at'], 'Y-m-d H:i') }}</span>
                  @if ($canEdit)
                    <a href="{{ $projectBase }}/notatki/{{ $note['uuid'] }}" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">Edytuj<span class="sr-only">: {{ $note['title'] }}</span></a>
                  @endif
                </p>
              </x-bstorm.card>
            </li>
          @endforeach
        </ul>
      @else
        <x-bstorm.state type="empty" title="Brak notatek">
          Notatki uzupełniają wiedzę o projekcie — np. ustalenia z rozmowy albo opis materiału, którego nie da się odczytać (brak OCR).
        </x-bstorm.state>
      @endif
    </section>

    @if ($canEdit)
      <x-bstorm.card title="Nowa notatka" class="self-start">
        <form method="post" class="flex flex-col gap-4" novalidate>
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
          <x-bstorm.field id="note-title" name="title" label="Tytuł" required maxlength="190" :value="$old['title'] ?? ''" :error="$formErrors['title'] ?? null" />
          <x-bstorm.field id="note-body" name="body" label="Treść" type="textarea" rows="6" required :error="$formErrors['body'] ?? null">{{ $old['body'] ?? '' }}</x-bstorm.field>
          <div><x-bstorm.button type="submit">Dodaj notatkę</x-bstorm.button></div>
        </form>
      </x-bstorm.card>
    @endif
  </div>
@endsection
