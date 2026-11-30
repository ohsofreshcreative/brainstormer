@extends('brainstormer.layouts.app')

@section('title', 'Konflikt źródeł · ' . $project['name'])

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.knowledge.partials.subnav', ['knowledgeTab' => 'konflikty'])

  @if (! empty($formErrors['form']))
    <x-bstorm.state type="error" title="Nie rozstrzygnięto" class="mb-6" live>{{ $formErrors['form'] }}</x-bstorm.state>
  @endif

  <div class="mb-4 flex flex-wrap items-center gap-3">
    <h2 class="text-lg font-semibold">Konflikt źródeł</h2>
    <x-bstorm.status :status="$conflict['status']" />
  </div>
  <p class="mb-6 max-w-3xl break-words">{{ $conflict['description'] }}</p>

  <div class="mb-6 grid gap-6 lg:grid-cols-2">
    @foreach (['a' => $refsA, 'b' => $refsB] as $side => $refs)
      <x-bstorm.card>
        <p class="text-sm font-semibold text-bs-muted">Wpis {{ strtoupper($side) }} · rewizja {{ $conflict['revision_' . $side . '_no'] }} (z chwili zgłoszenia)</p>
        <h3 class="mb-2 mt-1 break-words text-lg font-semibold"><a href="{{ $knowledgeBase }}/{{ $conflict['item_' . $side . '_uuid'] }}" class="text-bs-link underline-offset-2 hover:underline">{{ $conflict['title_' . $side] }}</a></h3>
        <p class="mb-2 text-sm">{{ $catalog['types'][$conflict['type_' . $side]] ?? '' }}</p>
        <div class="whitespace-pre-line break-words">{{ $conflict['body_' . $side] }}</div>
        <h4 class="mb-1 mt-4 text-sm font-semibold">Źródła</h4>
        @forelse ($refs as $ref)
          <p class="break-words text-sm text-bs-muted">{{ $ref['label'] }}</p>
        @empty
          <p class="text-sm font-medium text-bs-warning">⚠ Brak evidence</p>
        @endforelse
      </x-bstorm.card>
    @endforeach
  </div>

  @if ($conflict['status'] === 'resolved')
    <x-bstorm.card title="Rozstrzygnięcie">
      <p>{{ $catalog['resolutions'][$conflict['resolution']] ?? $conflict['resolution'] }}</p>
      <p class="mt-2 break-words text-bs-muted">{{ $conflict['resolution_note'] }} · {{ get_date_from_gmt($conflict['resolved_at'], 'Y-m-d H:i') }}</p>
    </x-bstorm.card>
  @elseif ($canEdit)
    <x-bstorm.card title="Rozstrzygnij">
      <form method="post" class="flex flex-col gap-4" novalidate>
        <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
        <fieldset class="flex flex-col gap-2" @if (! empty($formErrors['resolution'])) aria-describedby="resolution-error" @endif>
          <legend class="mb-1 font-medium">Decyzja</legend>
          @foreach ($catalog['resolutions'] as $value => $label)
            <label class="inline-flex min-h-11 items-center gap-2"><input type="radio" name="resolution" value="{{ $value }}" @checked(($old['resolution'] ?? '') === $value) class="size-5 accent-bs-accent"> {{ $label }}</label>
          @endforeach
          @if (! empty($formErrors['resolution']))<p id="resolution-error" class="text-sm font-medium text-bs-danger">{{ $formErrors['resolution'] }}</p>@endif
        </fieldset>
        <x-bstorm.field id="resolution-note" name="note" label="Uzasadnienie" type="textarea" rows="3" required maxlength="1000" :error="$formErrors['note'] ?? null">{{ $old['note'] ?? '' }}</x-bstorm.field>
        <div><x-bstorm.button type="submit">Rozstrzygnij</x-bstorm.button></div>
      </form>
      <p class="mt-3 text-sm text-bs-muted">Wpis przegrany zostaje odrzucony (nowa decyzja w historii), ale nie jest usuwany — jego rewizje i źródła pozostają do wglądu.</p>
    </x-bstorm.card>
  @endif
@endsection
