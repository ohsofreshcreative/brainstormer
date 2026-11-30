@extends('brainstormer.layouts.app')

@section('title', 'Szablony')

@section('content')
  <x-bstorm.page-header title="Szablony i tła" eyebrow="Moduł">
    <x-slot:meta><span class="text-bs-muted">Szablony UX i marketingowe, tła okładek i wnętrza oraz biblioteka obrazów należą do projektu — wybierz projekt.</span></x-slot:meta>
  </x-bstorm.page-header>

  @if ($projects)
    <ul class="flex flex-col gap-3">
      @foreach ($projects as $project)
        <li class="min-w-0 bs-glass rounded-bs-card p-4">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <a href="{{ \App\Brainstormer\Support\Config::url('projekty/' . $project['uuid'] . '/szablony') }}" class="min-w-0 break-words font-semibold text-bs-link underline-offset-2 hover:underline">{{ $project['name'] }}</a>
            <x-bstorm.status :status="$project['status']" />
          </div>
        </li>
      @endforeach
    </ul>
  @else
    <x-bstorm.state type="empty" title="Brak projektów">Szablony ustawia się w projekcie. <a href="{{ \App\Brainstormer\Support\Config::url('projekty') }}" class="text-bs-link underline underline-offset-2">Przejdź do projektów</a>.</x-bstorm.state>
  @endif
@endsection
