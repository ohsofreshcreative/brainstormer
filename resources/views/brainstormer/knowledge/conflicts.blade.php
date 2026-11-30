@extends('brainstormer.layouts.app')

@section('title', 'Konflikty źródeł · ' . $project['name'])

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.knowledge.partials.subnav', ['knowledgeTab' => 'konflikty'])

  <p class="mb-4 max-w-3xl text-bs-muted">Rozbieżne źródła są zachowane obok siebie, aż ktoś świadomie je rozstrzygnie. Wpis z otwartym konfliktem nie może zostać zatwierdzony.</p>

  @if ($conflicts)
    <ul class="flex flex-col gap-3">
      @foreach ($conflicts as $conflict)
        <li class="min-w-0 bs-glass rounded-bs-card p-4">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <a href="{{ $knowledgeBase }}/konflikty/{{ $conflict['uuid'] }}" class="min-w-0 break-words font-semibold text-bs-link underline-offset-2 hover:underline">{{ $conflict['title_a'] }} ↔ {{ $conflict['title_b'] }}</a>
            <x-bstorm.status :status="$conflict['status']" />
          </div>
          <p class="mt-1 break-words text-sm text-bs-muted">{{ $conflict['description'] }}</p>
        </li>
      @endforeach
    </ul>
  @else
    <x-bstorm.state type="empty" title="Brak konfliktów">Rozbieżność zgłasza się na stronie wpisu („Zgłoś konflikt”), wskazując drugi wpis, który mu przeczy.</x-bstorm.state>
  @endif
@endsection
