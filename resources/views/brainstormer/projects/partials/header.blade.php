{{-- Nagłówek projektu wg dashboard.png: ścieżka, tytuł z kapsułą stanu, akcje, 3 zakładki etapów --}}
@php
  $sectionLabel = $sectionLabels[$activeTab] ?? null;
  $titleText = $sectionLabel ? $sectionLabel . ' · ' . $project['name'] : $project['name'];
@endphp

<header class="mb-6">
  <nav aria-label="Ścieżka" class="text-sm text-bs-muted">
    <ol class="flex flex-wrap items-center gap-2">
      <li><a href="{{ $projectsUrl }}" class="hover:text-bs-text hover:underline">Projekty</a></li>
      <li aria-hidden="true">/</li>
      <li class="min-w-0 break-words">
        @if ($sectionLabel)
          <a href="{{ $projectBase }}" class="hover:text-bs-text hover:underline">{{ $project['name'] }}</a>
        @else
          <span aria-current="page" class="font-medium text-bs-text">{{ $project['name'] }}</span>
        @endif
      </li>
      @if ($sectionLabel)
        <li aria-hidden="true">/</li>
        <li><span aria-current="page" class="font-medium text-bs-text">{{ $sectionLabel }}</span></li>
      @endif
    </ol>
  </nav>

  <div class="mt-3 flex flex-wrap items-center justify-between gap-4">
    <div class="flex min-w-0 flex-wrap items-center gap-3">
      <h1 class="break-words text-2xl font-bold md:text-[2rem]">{{ $titleText }}</h1>
      <span class="rounded-full bg-bs-accent-soft px-3 py-1 text-sm font-medium text-bs-link">
        {{ $project['status'] === 'archived' ? 'Zarchiwizowany' : 'Wersja robocza' }}
      </span>
    </div>

    <div class="flex flex-wrap items-center gap-3">
      <a href="{{ $projectBase }}/czlonkowie" @if ($activeTab === 'czlonkowie') aria-current="page" @endif
        class="inline-flex min-h-11 items-center gap-2 bs-glass rounded-bs-control px-4 font-medium hover:border-bs-accent aria-[current=page]:border-bs-accent">
        <x-bstorm.icon name="share" />Udostępnij
      </a>
      @isset($headerActions)
        {!! $headerActions !!}
      @endisset
      <details class="relative" data-bs-menu>
        <summary aria-label="Więcej opcji projektu" class="inline-flex min-h-11 min-w-11 cursor-pointer list-none items-center justify-center bs-glass rounded-bs-control hover:border-bs-accent [&::-webkit-details-marker]:hidden">
          <x-bstorm.icon name="more" />
        </summary>
        <ul class="bs-glass absolute right-0 z-20 mt-2 w-60 rounded-bs-control p-1">
          @foreach ($projectMenu as [$label, $url])
            <li><a href="{{ $url }}" class="flex min-h-11 items-center rounded-lg px-3 hover:bg-bs-accent-soft">{{ $label }}</a></li>
          @endforeach
        </ul>
      </details>
    </div>
  </div>

  <nav aria-label="Etapy projektu" class="mt-4 overflow-x-auto border-b border-bs-border">
    <ul class="flex gap-2">
      @foreach ($projectTabs as $key => [$label, $url, $icon])
        <li class="shrink-0">
          <a href="{{ $url }}" @if ($activeTab === $key) aria-current="page" @endif
            class="-mb-px inline-flex min-h-12 items-center gap-2 border-b-[3px] border-transparent px-5 font-medium text-bs-muted hover:text-bs-text aria-[current=page]:border-bs-accent aria-[current=page]:text-bs-link">
            <x-bstorm.icon :name="$icon" />{{ $label }}
          </a>
        </li>
      @endforeach
    </ul>
  </nav>

  @if ($activeTab === 'wiedza')
    <nav aria-label="Baza wiedzy" class="mt-4">
      <ul class="bs-glass inline-flex flex-wrap gap-1 rounded-bs-control p-1">
        @foreach ([['wiedza', 'Wnioski', '/wiedza'], ['materialy', 'Materiały projektu', '/materialy']] as [$key, $label, $path])
          <li>
            <a href="{{ $projectBase . $path }}" @if ($activeTab === $key) aria-current="page" @endif
              class="inline-flex min-h-10 items-center rounded-lg px-4 font-medium text-bs-muted hover:text-bs-text aria-[current=page]:bg-bs-accent-soft aria-[current=page]:text-bs-link">{{ $label }}</a>
          </li>
        @endforeach
      </ul>
    </nav>
  @endif
</header>

@if ($project['status'] === 'archived')
  <x-bstorm.state type="unconfigured" title="Projekt zarchiwizowany" class="mb-6">
    Dane są dostępne tylko do odczytu. Przywrócić projekt może właściciel lub administrator („⋯” → Ustawienia projektu).
  </x-bstorm.state>
@endif

@include('brainstormer.projects.partials.flash')
