{{-- Inspektor planszy (szkielet): Treść / Układ / Tło. Pola nieaktywne — edycja w etapach 11–12. --}}
<x-bstorm.tabs id="{{ $inspectorId ?? 'inspector' }}" label="Inspektor planszy" :tabs="['tresc' => 'Treść', 'uklad' => 'Układ', 'tlo' => 'Tło']">
  <x-slot:tresc>
    <div class="flex flex-col gap-4">
      <x-bstorm.field id="{{ $inspectorId ?? 'inspector' }}-title" label="Tytuł planszy" value="Persona: kierowniczka zakupów" disabled hint="Edycja treści — etap 11." />
      <x-bstorm.field id="{{ $inspectorId ?? 'inspector' }}-text" label="Treść" type="textarea" disabled>Opis demonstracyjny.</x-bstorm.field>
    </div>
  </x-slot:tresc>
  <x-slot:uklad>
    <x-bstorm.field id="{{ $inspectorId ?? 'inspector' }}-layout" label="Układ" type="select" :options="['1' => 'Tytuł + treść', '2' => '2 kolumny', '3' => '3 kolumny', 'persona' => 'Persona']" disabled hint="Kontrolowane layouty — etap 11." />
  </x-slot:uklad>
  <x-slot:tlo>
    <x-bstorm.field id="{{ $inspectorId ?? 'inspector' }}-bg" label="Tło planszy" type="select" :options="['inherit' => 'Dziedziczone z dokumentu', 'color' => 'Kolor', 'gradient' => 'Gradient', 'image' => 'Obraz']" disabled hint="Osobne tła okładek i wnętrza — etap 12." />
  </x-slot:tlo>
</x-bstorm.tabs>
