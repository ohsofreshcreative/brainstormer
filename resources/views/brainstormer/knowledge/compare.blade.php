@extends('brainstormer.layouts.app')

@section('title', 'Porównanie rewizji · ' . $item['title'])

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4"><a href="{{ $knowledgeBase }}/{{ $item['uuid'] }}" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Wróć do wpisu</a></p>

  <x-bstorm.card :title="'Porównanie rewizji: ' . $item['title']">
    <form method="get" class="mb-6 flex flex-wrap items-end gap-3">
      <x-bstorm.field id="cmp-from" name="od" label="Rewizja" type="select" :options="array_combine($revisionNumbers, $revisionNumbers)" :selected="$a['revision_no'] ?? null" />
      <x-bstorm.field id="cmp-to" name="do" label="z rewizją" type="select" :options="array_combine($revisionNumbers, $revisionNumbers)" :selected="$b['revision_no'] ?? null" />
      <x-bstorm.button type="submit" variant="secondary">Porównaj</x-bstorm.button>
    </form>

    @if ($a && $b && (int) $a['id'] === (int) $b['id'])
      <x-bstorm.state type="empty" title="Wybrano tę samą rewizję">Wybierz dwie różne rewizje.</x-bstorm.state>
    @elseif ($diff)
      <p class="mb-4 text-sm text-bs-muted">
        Rewizja {{ $a['revision_no'] }} (<x-bstorm.status :status="$a['status']" />) → rewizja {{ $b['revision_no'] }} (<x-bstorm.status :status="$b['status']" />)
      </p>
      @include('brainstormer.knowledge.partials.revision-diff', ['labelA' => 'Rewizja ' . $a['revision_no'], 'labelB' => 'Rewizja ' . $b['revision_no']])
    @else
      <x-bstorm.state type="empty" title="Wpis ma jedną rewizję">Porównanie będzie dostępne po zapisaniu kolejnej rewizji.</x-bstorm.state>
    @endif
  </x-bstorm.card>
@endsection
