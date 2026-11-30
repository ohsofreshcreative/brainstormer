@extends('brainstormer.layouts.app')

@section('title', 'Discovery · ' . $project['name'])

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-6 max-w-3xl text-bs-muted">
    Sesja Discovery to przygotowanie i przebieg warsztatu: cel, zakres, agenda, sekcje i pytania powiązane z obszarami wiedzy.
    Działa w całości w aplikacji — FigJam nie jest wymagany. Odpowiedzi zapisują się z autorem, źródłem i wersją.
  </p>

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <x-bstorm.card title="Sesje">
      @if ($sessions)
        <ul class="flex flex-col divide-y divide-bs-border">
          @foreach ($sessions as $s)
            <li class="flex min-w-0 flex-wrap items-start justify-between gap-2 py-3">
              <div class="min-w-0">
                <a href="{{ $projectBase }}/discovery/{{ $s['uuid'] }}" class="break-words font-medium text-bs-link underline underline-offset-2">{{ $s['title'] }}</a>
                <p class="mt-1 flex flex-wrap gap-x-3 text-sm text-bs-muted">
                  <span>pytania: {{ $s['question_count'] }} (w zestawie {{ $s['selected_count'] }})</span>
                  <span>z odpowiedzią lub stanem: {{ $s['answered_count'] }}</span>
                  <span>zmiana: {{ get_date_from_gmt($s['updated_at'], 'Y-m-d H:i') }}, {{ $s['author'] }}</span>
                </p>
              </div>
              @php $approved = in_array($s['status'], ['approved', 'completed'], true) && (int) $s['approved_set_version'] === (int) $s['set_version']; @endphp
              <x-bstorm.status :status="$approved ? $s['status'] : 'draft'" />
            </li>
          @endforeach
        </ul>
      @else
        <x-bstorm.state type="empty" title="Brak sesji Discovery">Utwórz pierwszą sesję — pytania dodasz ręcznie, z sugestii braków albo z propozycji AI.</x-bstorm.state>
      @endif
    </x-bstorm.card>

    @if ($canEdit)
      <x-bstorm.card title="Nowa sesja">
        <form method="post" class="flex flex-col gap-4" novalidate>
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
          <x-bstorm.field id="session-title" name="title" label="Nazwa sesji (wymagana)" required maxlength="190" :value="$old['title'] ?? ''" :error="$formErrors['title'] ?? null" />
          <x-bstorm.field id="session-goal" name="goal" label="Cel warsztatu" type="textarea" rows="3" :error="$formErrors['goal'] ?? null">{{ $old['goal'] ?? '' }}</x-bstorm.field>
          <x-bstorm.field id="session-scope" name="scope" label="Zakres" type="textarea" rows="3" :error="$formErrors['scope'] ?? null">{{ $old['scope'] ?? '' }}</x-bstorm.field>
          <x-bstorm.field id="session-agenda" name="agenda" label="Agenda" type="textarea" rows="4" hint="Np. godziny i bloki warsztatu — jedna pozycja w linii." :error="$formErrors['agenda'] ?? null">{{ $old['agenda'] ?? '' }}</x-bstorm.field>
          <div><x-bstorm.button type="submit">Utwórz sesję</x-bstorm.button></div>
        </form>
      </x-bstorm.card>
    @else
      <x-bstorm.card title="Tryb odczytu"><p class="text-sm text-bs-muted">Masz dostęp tylko do odczytu — tworzenie sesji i edycja wymagają roli edytora.</p></x-bstorm.card>
    @endif
  </div>
@endsection
