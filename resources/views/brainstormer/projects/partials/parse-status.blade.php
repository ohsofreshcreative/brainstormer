@php
  $labels = [
    'pending' => ['queued', 'W kolejce do odczytu'],
    'parsing' => ['parsing', 'Odczyt w toku'],
    'parsed' => ['parsed', 'Tekst odczytany'],
    'partial' => ['partial', 'Odczyt częściowy'],
    'unreadable' => ['unreadable', 'Brak tekstu (bez OCR)'],
    'failed' => ['failed', 'Błąd odczytu'],
  ];
  [$statusKey, $statusLabel] = $labels[$status] ?? ['pending', $status];
@endphp
<x-bstorm.status :status="$statusKey" :label="$statusLabel" />
