{{-- Pole tła slotu (cover|content) w formularzu szablonu projektu: dziedzicz z szablonu albo własne. --}}
@php
  $own = isset($form[$slot]);
  $bg = $form[$slot] ?? $effective[$slot];
  $stops = $bg['gradient']['stops'] ?? [['color' => $bg['color'] ?? '#ffffff', 'at' => 0], ['color' => $bg['color'] ?? '#ffffff', 'at' => 100]];
  $p = 'bs-th-' . $slot;
  $input = 'min-h-11 w-full rounded-lg border border-bs-border-strong bg-bs-surface px-3';
  $paint = $contrast[$slot];
@endphp
<fieldset class="min-w-0 rounded-xl border border-bs-border p-4" data-bs-theme-slot="{{ $slot }}">
  <legend class="px-1 font-semibold">{{ $slotLabel }}</legend>

  <div class="flex flex-wrap gap-4">
    <label class="inline-flex min-h-11 items-center gap-2"><input type="radio" name="{{ $slot }}[mode]" value="inherit" @checked(! $own) @disabled(! $canEdit)> Dziedzicz z szablonu „{{ $effective['preset']['label'] }}”</label>
    <label class="inline-flex min-h-11 items-center gap-2"><input type="radio" name="{{ $slot }}[mode]" value="own" @checked($own) @disabled(! $canEdit)> Własne tło projektu</label>
  </div>

  <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
    <x-bstorm.field :id="$p . '-kind'" :name="$slot . '[kind]'" label="Rodzaj" type="select" :options="\App\Brainstormer\Strategy\Theme::KINDS" :selected="$bg['kind']" :disabled="! $canEdit" />
    <x-bstorm.field :id="$p . '-color'" :name="$slot . '[color]'" label="Kolor (bazowy)" type="color" :value="$bg['color']" :disabled="! $canEdit" />
    <x-bstorm.field :id="$p . '-text'" :name="$slot . '[text]'" label="Kolor tekstu" type="select" :options="\App\Brainstormer\Strategy\Theme::TEXTS" :selected="$bg['text'] ?? 'auto'" :disabled="! $canEdit" />
  </div>

  <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
    <x-bstorm.field :id="$p . '-angle'" :name="$slot . '[angle]'" label="Gradient: kąt (°)" type="number" min="0" max="360" :value="$bg['gradient']['angle'] ?? 135" :disabled="! $canEdit" />
    @foreach (array_slice(array_pad($stops, 2, end($stops)), 0, 2) as $i => $stop)
      <x-bstorm.field :id="$p . '-stop' . $i" :name="$slot . '[stop_color][]'" :label="'Kolor ' . ($i + 1)" type="color" :value="$stop['color']" :disabled="! $canEdit" />
      <x-bstorm.field :id="$p . '-at' . $i" :name="$slot . '[stop_at][]'" :label="'Pozycja ' . ($i + 1) . ' (%)'" type="number" min="0" max="100" :value="$stop['at']" :disabled="! $canEdit" />
    @endforeach
  </div>

  <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
    <x-bstorm.field :id="$p . '-asset'" :name="$slot . '[asset]'" label="Obraz z biblioteki" type="select" :options="['' => '— wybierz —'] + collect($library)->mapWithKeys(fn ($a) => [$a['uuid'] => ($a['label'] ?: 'Obraz') . ' · ' . $a['width'] . '×' . $a['height']])->all()" :selected="$bg['image']['asset'] ?? ''" :disabled="! $canEdit" />
    <x-bstorm.field :id="$p . '-fit'" :name="$slot . '[fit]'" label="Kadrowanie" type="select" :options="\App\Brainstormer\Strategy\Theme::FITS" :selected="$bg['image']['fit'] ?? 'cover'" :disabled="! $canEdit" />
    <div class="grid grid-cols-2 gap-3">
      <x-bstorm.field :id="$p . '-x'" :name="$slot . '[x]'" label="Punkt X (%)" type="number" min="0" max="100" :value="$bg['image']['x'] ?? 50" :disabled="! $canEdit" />
      <x-bstorm.field :id="$p . '-y'" :name="$slot . '[y]'" label="Punkt Y (%)" type="number" min="0" max="100" :value="$bg['image']['y'] ?? 50" :disabled="! $canEdit" />
    </div>
    <x-bstorm.field :id="$p . '-ovc'" :name="$slot . '[overlay_color]'" label="Nakładka: kolor" type="color" :value="$bg['overlay']['color'] ?? '#000000'" :disabled="! $canEdit" />
    <x-bstorm.field :id="$p . '-ovo'" :name="$slot . '[overlay_opacity]'" label="Nakładka: krycie (0–90%)" type="number" min="0" max="90" :value="$bg['overlay']['opacity'] ?? 0" :disabled="! $canEdit" />
  </div>

  <p class="mt-3 text-sm" data-bs-contrast="{{ $paint['level'] }}">
    Kontrast tekstu (zapisane ustawienie, najgorszy punkt tła): <strong>{{ number_format($paint['contrast'], 2, ',', '') }}:1</strong> —
    {{ ['ok' => '✓ spełnia WCAG AA (4,5:1)', 'low' => '⚠ poniżej AA — tylko duże nagłówki (≥ 3:1)', 'fail' => '✕ za niski — zmień kolor tekstu, nakładkę albo tło'][$paint['level']] }}
  </p>
</fieldset>
