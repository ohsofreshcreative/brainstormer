@props(['status' => 'pending', 'label' => null])

{{-- Status zawsze z ikoną i etykietą, kolor tylko jako dodatkowy sygnał --}}
@php
  $map = [
    'done' => ['✓', 'Ukończony', 'bg-bs-success-soft text-bs-success'],
    'available' => ['✓', 'Dostępny', 'bg-bs-success-soft text-bs-success'],
    'running' => ['◐', 'W toku', 'bg-bs-info-soft text-bs-info'],
    'partial' => ['◑', 'Częściowo dostępny', 'bg-bs-info-soft text-bs-info'],
    'pending' => ['○', 'Oczekuje', 'bg-bs-workspace text-bs-muted'],
    'planned' => ['◇', 'W przygotowaniu', 'bg-bs-workspace text-bs-muted'],
    'stale' => ['↻', 'Nieaktualny', 'bg-bs-warning-soft text-bs-warning'],
    'blocked' => ['■', 'Zablokowany', 'bg-bs-danger-soft text-bs-danger'],
    'failed' => ['✕', 'Niepowodzenie', 'bg-bs-danger-soft text-bs-danger'],
    'interrupted' => ['‖', 'Przerwany', 'bg-bs-warning-soft text-bs-warning'],
    'invalid' => ['⚠', 'Raport niepoprawny', 'bg-bs-danger-soft text-bs-danger'],
    'demo' => ['◆', 'Dane demonstracyjne', 'bg-bs-accent-soft text-bs-link'],
    'queued' => ['○', 'W kolejce', 'bg-bs-info-soft text-bs-info'],
    'parsing' => ['◐', 'Odczyt w toku', 'bg-bs-info-soft text-bs-info'],
    'parsed' => ['✓', 'Tekst odczytany', 'bg-bs-success-soft text-bs-success'],
    'unreadable' => ['⊘', 'Brak tekstu (bez OCR)', 'bg-bs-warning-soft text-bs-warning'],
    'active' => ['●', 'Aktywny', 'bg-bs-success-soft text-bs-success'],
    'archived' => ['▣', 'Zarchiwizowany', 'bg-bs-workspace text-bs-muted'],
    'succeeded' => ['✓', 'Zakończony', 'bg-bs-success-soft text-bs-success'],
    'cancelled' => ['⊘', 'Anulowany', 'bg-bs-workspace text-bs-muted'],
    'review' => ['◐', 'Do przeglądu', 'bg-bs-info-soft text-bs-info'],
    'approved' => ['✓', 'Zatwierdzony', 'bg-bs-success-soft text-bs-success'],
    'rejected' => ['✕', 'Odrzucony', 'bg-bs-danger-soft text-bs-danger'],
    'open' => ['⚠', 'Do rozstrzygnięcia', 'bg-bs-warning-soft text-bs-warning'],
    'resolved' => ['✓', 'Rozstrzygnięty', 'bg-bs-success-soft text-bs-success'],
    'accepted' => ['✓', 'Zastosowana', 'bg-bs-success-soft text-bs-success'],
    'conflict' => ['⚠', 'Konflikt wersji', 'bg-bs-warning-soft text-bs-warning'],
    'fixture' => ['◆', 'FIXTURE — wynik syntetyczny', 'bg-bs-accent-soft text-bs-link'],
    'live' => ['●', 'LIVE — model dostawcy', 'bg-bs-success-soft text-bs-success'],
    'unconfigured' => ['⚙', 'Nieskonfigurowane', 'bg-bs-workspace text-bs-muted'],
    'off' => ['⊘', 'Wyłączone', 'bg-bs-workspace text-bs-muted'],
    'missing' => ['?', 'Brak joba', 'bg-bs-danger-soft text-bs-danger'],
    'draft' => ['✎', 'Szkic', 'bg-bs-workspace text-bs-muted'],
    'completed' => ['✓', 'Warsztat zakończony', 'bg-bs-success-soft text-bs-success'],
    'answered' => ['✓', 'Odpowiedź', 'bg-bs-success-soft text-bs-success'],
    'unknown' => ['?', 'Nie wiadomo', 'bg-bs-warning-soft text-bs-warning'],
    'not_applicable' => ['–', 'Nie dotyczy', 'bg-bs-workspace text-bs-muted'],
    'empty' => ['○', 'Brak odpowiedzi', 'bg-bs-workspace text-bs-muted'],
    'new' => ['+', 'Nowa', 'bg-bs-info-soft text-bs-info'],
    'changed' => ['✎', 'Zmieniona', 'bg-bs-info-soft text-bs-info'],
    'unchanged' => ['=', 'Bez zmian', 'bg-bs-workspace text-bs-muted'],
    'exported' => ['↗', 'Plik eksportu', 'bg-bs-workspace text-bs-muted'],
    'previewed' => ['◐', 'Podgląd — nic nie zapisano', 'bg-bs-info-soft text-bs-info'],
    'applying' => ['◌', 'Zapisywanie', 'bg-bs-info-soft text-bs-info'],
    'applied' => ['✓', 'Zastosowano', 'bg-bs-success-soft text-bs-success'],
    'accepting' => ['◌', 'W trakcie akceptacji', 'bg-bs-info-soft text-bs-info'],
    'superseded' => ['⤳', 'Zastąpiona nowszą syntezą', 'bg-bs-workspace text-bs-muted'],
    'no_slot' => ['○', 'Brak miejsca na odpowiedź', 'bg-bs-workspace text-bs-muted'],
  ];
  [$icon, $defaultLabel, $classes] = $map[$status] ?? $map['pending'];
@endphp

<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-sm font-medium ' . $classes]) }}>
  <span aria-hidden="true">{{ $icon }}</span>{{ $label ?? $defaultLabel }}
</span>
