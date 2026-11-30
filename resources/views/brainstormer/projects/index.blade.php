@extends('brainstormer.layouts.app')

@section('title', 'Projekty')

@section('content')
  <x-bstorm.page-header title="Projekty">
    <x-slot:actions>
      @if ($canCreate)
        <x-bstorm.button :href="\App\Brainstormer\Support\Config::url('projekty/nowy')">Nowy projekt</x-bstorm.button>
      @endif
    </x-slot:actions>
  </x-bstorm.page-header>

  @include('brainstormer.projects.partials.flash')

  <form method="get" role="search" aria-label="Filtruj projekty" class="mb-6 grid gap-4 bs-glass rounded-bs-card p-4 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)_auto] md:items-end">
    <x-bstorm.field id="filter-q" name="q" label="Szukaj (nazwa, firma)" :value="$filters['q']" />
    <x-bstorm.field id="filter-industry" name="branza" label="Branża" type="select"
      :options="['' => 'Wszystkie'] + array_combine($industries, $industries)" :selected="$filters['industry']" />
    <x-bstorm.field id="filter-status" name="status" label="Status" type="select"
      :options="['active' => 'Aktywne', 'archived' => 'Zarchiwizowane', 'all' => 'Wszystkie']" :selected="$filters['status']" />
    <div class="flex flex-wrap gap-3">
      <x-bstorm.button type="submit" variant="secondary">Filtruj</x-bstorm.button>
      @if ($filtered)
        <x-bstorm.button variant="ghost" :href="\App\Brainstormer\Support\Config::url('projekty')">Wyczyść</x-bstorm.button>
      @endif
    </div>
  </form>

  @if ($projects)
    <x-bstorm.pagination :paging="$paging" label="Stronicowanie projektów" class="mb-3" />
    <ul class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
      @foreach ($projects as $item)
        <li class="min-w-0">
          <a href="{{ \App\Brainstormer\Support\Config::url('projekty/' . $item['uuid']) }}" class="flex h-full flex-col gap-2 bs-glass rounded-bs-card p-5 hover:border-bs-accent">
            <span class="flex flex-wrap items-start justify-between gap-2">
              <span class="min-w-0 break-words text-lg font-semibold">{{ $item['name'] }}</span>
              @if ($item['status'] === 'archived')
                <x-bstorm.status status="archived" />
              @endif
            </span>
            <span class="break-words text-bs-muted">
              {{ $item['company'] ?: 'Firma nieuzupełniona' }}@if ($item['industry']) · {{ $item['industry'] }}@endif
            </span>
            <span class="mt-auto flex flex-wrap gap-x-4 gap-y-1 text-sm text-bs-muted">
              <span>Materiały: {{ $item['sources_count'] }}</span>
              <span>Członkowie: {{ $item['members_count'] }}</span>
              <span>Zmiana: {{ get_date_from_gmt($item['updated_at'], 'Y-m-d H:i') }}</span>
            </span>
          </a>
        </li>
      @endforeach
    </ul>
    @if ($paging['pages'] > 1)
      <x-bstorm.pagination :paging="$paging" label="Stronicowanie projektów (dół listy)" class="mt-4" />
    @endif
  @elseif ($filtered)
    <x-bstorm.state type="empty" title="Brak projektów spełniających filtry">
      Zmień kryteria wyszukiwania lub wyczyść filtry.
    </x-bstorm.state>
  @else
    <x-bstorm.state type="empty" title="Nie masz jeszcze żadnych projektów">
      @if ($canCreate)
        Utwórz pierwszy projekt — dodasz w nim brief, członków, notatki i materiały klienta.
      @else
        Projekty pojawią się tutaj, gdy właściciel projektu doda Cię jako członka.
      @endif
    </x-bstorm.state>
  @endif
@endsection
