@props(['id', 'title', 'side' => 'right', 'breakpoint' => 'always'])

{{--
  Drawer: modalny panel z pułapką fokusu i Esc (resources/js/brainstormer.js).
  breakpoint=xl — poniżej 1280 px drawer, od 1280 px zwykła kolumna (panele edytora).
  Klasy zapisane dosłownie, bo Tailwind skanuje źródła.
--}}
@php
  $static = $breakpoint === 'xl';
  $left = $side === 'left';

  if ($static) {
    $wrapper = 'max-xl:fixed max-xl:inset-0 max-xl:z-40 max-xl:invisible max-xl:data-[open=true]:visible xl:block xl:min-w-0';
    $panel = $left
      ? 'max-xl:absolute max-xl:inset-y-0 max-xl:left-0 max-xl:w-80 max-xl:max-w-[85vw] max-xl:overflow-y-auto max-xl:shadow-xl flex flex-col bg-bs-surface p-5 xl:h-full'
      : 'max-xl:absolute max-xl:inset-y-0 max-xl:right-0 max-xl:w-80 max-xl:max-w-[85vw] max-xl:overflow-y-auto max-xl:shadow-xl flex flex-col bg-bs-surface p-5 xl:h-full';
  } else {
    $wrapper = 'fixed inset-0 z-40 invisible data-[open=true]:visible';
    $panel = $left
      ? 'absolute inset-y-0 left-0 flex w-80 max-w-[85vw] flex-col overflow-y-auto bg-bs-surface p-5 shadow-xl'
      : 'absolute inset-y-0 right-0 flex w-80 max-w-[85vw] flex-col overflow-y-auto bg-bs-surface p-5 shadow-xl';
  }
@endphp

<div id="{{ $id }}" data-open="false" class="{{ $wrapper }}">
  <button type="button" data-bs-drawer-close tabindex="-1" aria-label="Zamknij panel"
    class="absolute inset-0 bg-bs-sidebar/50 {{ $static ? 'xl:hidden' : '' }}"></button>

  <section aria-label="{{ $title }}" {{ $attributes->merge(['class' => $panel]) }}>
    <div class="mb-4 flex items-center justify-between gap-3 {{ $static ? 'xl:hidden' : '' }}">
      <h2 class="text-lg font-semibold">{{ $title }}</h2>
      <x-bstorm.button variant="secondary" size="sm" data-bs-drawer-close>Zamknij</x-bstorm.button>
    </div>
    {{ $slot }}
  </section>
</div>
