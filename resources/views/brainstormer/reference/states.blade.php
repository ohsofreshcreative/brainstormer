@extends('brainstormer.layouts.app')

@section('title', 'Stany widoków')

@section('content')
  <x-bstorm.page-header :title="$demoProject" eyebrow="Widoki wzorcowe · stany (długi tytuł)">
    <x-slot:meta><x-bstorm.status status="demo" /></x-slot:meta>
  </x-bstorm.page-header>
  <x-bstorm.demo-notice />

  <div class="grid gap-4 xl:grid-cols-2">
    <x-bstorm.state type="loading" title="Ładowanie">
      Wczytuję dane projektu…
      <span class="mt-3 block h-3 w-2/3 rounded bg-bs-border motion-safe:animate-pulse"></span>
      <span class="mt-2 block h-3 w-1/2 rounded bg-bs-border motion-safe:animate-pulse"></span>
    </x-bstorm.state>

    <x-bstorm.state type="empty" title="Pusty projekt">
      Ten projekt nie ma jeszcze materiałów ani pytań Discovery.
      <x-slot:actions><x-bstorm.button unavailable="Dodawanie materiałów — etap 03.">Dodaj materiał</x-bstorm.button></x-slot:actions>
    </x-bstorm.state>

    <x-bstorm.state type="error" title="Błąd połączenia z API">
      Nie udało się pobrać danych. Zmiany nie zostały utracone; spróbuj ponownie.
      <x-slot:actions><x-bstorm.button variant="secondary" unavailable="Ponawianie żądań — wraz z modułami danych.">Spróbuj ponownie</x-bstorm.button></x-slot:actions>
    </x-bstorm.state>

    <x-bstorm.state type="partial" title="Dane częściowe">
      Wczytano 3 z 4 sekcji. Sekcja „Konkurencja” nie ma jeszcze zatwierdzonych faktów.
    </x-bstorm.state>

    <x-bstorm.state type="stale" title="Treść nieaktualna">
      Wspólna wiedza zmieniła się po wygenerowaniu tej sekcji. Przejrzyj propozycję aktualizacji — nic nie zostało nadpisane automatycznie.
    </x-bstorm.state>

    <x-bstorm.state type="unconfigured" title="Integracja nieskonfigurowana">
      Dostawca AI nie jest skonfigurowany. Aplikacja działa offline na danych fixture.
    </x-bstorm.state>

    <x-bstorm.state type="forbidden" title="Brak uprawnień">
      Twoja rola pozwala na odczyt tego projektu, ale nie na edycję.
    </x-bstorm.state>
  </div>
@endsection
