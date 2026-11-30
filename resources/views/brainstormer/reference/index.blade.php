@extends('brainstormer.layouts.app')

@section('title', 'Widoki wzorcowe')

@section('content')
  <x-bstorm.page-header title="Widoki wzorcowe" eyebrow="Design system" />
  <x-bstorm.demo-notice />

  @php
    $pages = [
      'komponenty' => ['Komponenty', 'Przyciski, formularze, zakładki, drawer, statusy, karty, miniatury i inspektor.'],
      'stany' => ['Stany widoków', 'Loading, empty, error, partial, stale, unconfigured, brak uprawnień i długi tytuł.'],
      'discovery' => ['Układ Discovery', 'Lista pytań, warsztat i podsumowanie odpowiedzi.'],
      'ux' => ['Układ UX Strategy', 'Struktura raportu UX wg szablonu.'],
      'marketing' => ['Układ Marketing Strategy', 'Struktura raportu marketingowego wg szablonu.'],
      'edytor' => ['Szkielet edytora plansz', 'Miniatury, plansza 16:9 i inspektor Treść / Układ / Tło.'],
    ];
  @endphp

  <ul class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
    @foreach ($pages as $slug => [$title, $text])
      <li>
        <a href="{{ \App\Brainstormer\Support\Config::url('wzorce/' . $slug) }}" class="block h-full bs-glass rounded-bs-card p-5 hover:border-bs-accent">
          <span class="block text-lg font-semibold">{{ $title }}</span>
          <span class="mt-1 block text-bs-muted">{{ $text }}</span>
        </a>
      </li>
    @endforeach
  </ul>
@endsection
