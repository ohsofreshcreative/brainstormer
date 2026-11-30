@extends('brainstormer.layouts.app')

@section('title', 'Snapshoty wiedzy · ' . $project['name'])

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.knowledge.partials.subnav', ['knowledgeTab' => 'snapshoty'])

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
    <section aria-labelledby="snap-heading" class="min-w-0">
      <h2 id="snap-heading" class="mb-2 text-lg font-semibold">Snapshoty ({{ count($snapshots) }})</h2>
      <p class="mb-4 max-w-3xl text-bs-muted">Snapshot to rewizja projektu: utrwala zatwierdzone rewizje wszystkich wpisów. Raport UX lub marketingowy opiera się na konkretnym snapshotcie, więc późniejsze edycje wiedzy go nie zmieniają.</p>
      @if ($snapshots)
        <ul class="flex flex-col gap-3">
          @foreach ($snapshots as $snapshot)
            <li class="min-w-0 bs-glass rounded-bs-card p-4">
              <a href="{{ $knowledgeBase }}/snapshoty/{{ $snapshot['uuid'] }}" class="break-words font-semibold text-bs-link underline-offset-2 hover:underline">{{ $snapshot['label'] }}</a>
              @if (($snapshot['purpose'] ?? '') === 'strategy')<span class="ml-2 text-sm font-medium text-bs-link">◆ do strategii</span>@endif
              <p class="mt-1 text-sm text-bs-muted">wpisów: {{ $snapshot['item_count'] }} · {{ $snapshot['author'] }} · {{ get_date_from_gmt($snapshot['created_at'], 'Y-m-d H:i') }}</p>
            </li>
          @endforeach
        </ul>
      @else
        <x-bstorm.state type="empty" title="Brak snapshotów">Snapshot można utworzyć, gdy co najmniej jeden wpis ma zatwierdzoną rewizję.</x-bstorm.state>
      @endif
    </section>

    @if ($canEdit)
      <x-bstorm.card title="Nowy snapshot">
        <form method="post" class="flex flex-col gap-4" novalidate>
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
          <x-bstorm.field id="snap-label" name="label" label="Nazwa (opcjonalnie)" maxlength="190" :error="$formErrors['label'] ?? null" hint="Np. „Po warsztacie Discovery”." />
          <p class="text-sm text-bs-muted">Zatwierdzonych wpisów: {{ $approvedCount }}. Wpisy do przeglądu i odrzucone nie trafiają do snapshotu.</p>
          <div>
            <x-bstorm.button type="submit" :unavailable="$approvedCount ? null : 'Brak zatwierdzonych wpisów.'">Utwórz snapshot</x-bstorm.button>
          </div>
        </form>
      </x-bstorm.card>
    @endif
  </div>
@endsection
