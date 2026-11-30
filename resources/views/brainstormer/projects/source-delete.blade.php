@extends('brainstormer.layouts.app')

@section('title', 'Usuń materiał · ' . $project['name'])

@section('content')
  @include('brainstormer.projects.partials.header')

  <x-bstorm.card title="Usunąć materiał?" class="max-w-2xl">
    <p class="break-words"><strong>{{ $source['title'] }}</strong> — wersji: {{ count($versions) }}.</p>

    @if ($references > 0)
      <x-bstorm.state type="forbidden" title="Materiał jest używany" class="mt-4">
        Ma {{ $references }} powiązań w wiedzy lub raportach. Usuń najpierw powiązania, aby nie osierocić źródeł.
      </x-bstorm.state>
    @else
      <ul class="mt-3 list-disc pl-5 text-bs-muted">
        <li>Pliki wszystkich wersji zostaną trwale usunięte z prywatnego storage.</li>
        <li>Odczytany tekst zostanie usunięty; wpis w rejestrze audytu pozostanie.</li>
        <li>Lokalne kopie zapasowe bazy są przechowywane do 14 dni.</li>
      </ul>

      <form method="post" class="mt-6 flex flex-col gap-4">
        <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
        <x-bstorm.field id="confirm-title" name="confirm" label="Wpisz nazwę materiału, aby potwierdzić" required autocomplete="off" :error="$formErrors['confirm'] ?? null" />
        <div class="flex flex-wrap gap-3">
          <x-bstorm.button type="submit" variant="danger">Usuń trwale</x-bstorm.button>
          <x-bstorm.button variant="secondary" :href="$projectBase . '/materialy/' . $source['uuid']">Anuluj</x-bstorm.button>
        </div>
      </form>
    @endif
  </x-bstorm.card>
@endsection
