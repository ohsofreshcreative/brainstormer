{{-- Układ pracy raportu strategii (UX / marketing): sekcje szablonu + karta stanu dokumentu --}}
<x-bstorm.page-header :title="$title" :eyebrow="'Widoki wzorcowe · układ ' . $title">
  <x-slot:meta><x-bstorm.status status="demo" /><span class="text-sm text-bs-muted">Moduł: etap {{ $stage }}</span></x-slot:meta>
  <x-slot:actions>
    <x-bstorm.button :unavailable="'Generowanie raportu — etap ' . $stage . '.'">Generuj szkic raportu</x-bstorm.button>
  </x-slot:actions>
</x-bstorm.page-header>
<x-bstorm.demo-notice />

<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,20rem)]">
  <x-bstorm.card title="Sekcje szablonu">
    <ol class="grid gap-3 md:grid-cols-2">
      @foreach ($sections as $section)
        <li class="flex min-w-0 items-center justify-between gap-3 rounded-lg border border-bs-border p-3">
          <span class="flex min-w-0 gap-3">
            <span class="font-semibold text-bs-link">{{ str_pad($loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
            <span class="break-words">{{ $section }}</span>
          </span>
          <x-bstorm.status :status="$loop->index < 2 ? 'stale' : 'pending'" :label="$loop->index < 2 ? 'Nieaktualna' : 'Brak treści'" />
        </li>
      @endforeach
    </ol>
  </x-bstorm.card>

  <div class="flex min-w-0 flex-col gap-6">
    <x-bstorm.card title="Dokument">
      <dl class="grid grid-cols-2 gap-3 text-sm">
        <dt class="text-bs-muted">Typ</dt><dd>{{ $title }}</dd>
        <dt class="text-bs-muted">Snapshot wiedzy</dt><dd>demo #1</dd>
        <dt class="text-bs-muted">Status</dt><dd>Szkic</dd>
      </dl>
    </x-bstorm.card>
    <x-bstorm.state type="stale" title="Wiedza zmieniła się">Dwie sekcje oparte są na starszym snapshotcie. Aktualizacja będzie propozycją do przeglądu.</x-bstorm.state>
  </div>
</div>
