@extends('brainstormer.layouts.app')

@section('title', 'Szablony · ' . $project['name'])

@php
  $sourceLabels = ['preset' => 'szablon', 'project' => 'projekt', 'document' => 'dokument'];
  $input = 'min-h-11 w-full rounded-lg border border-bs-border-strong bg-bs-surface px-3';
  $brand = $form['brand'] ?? [];
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <x-bstorm.page-header title="Szablony i tła" :eyebrow="$typeLabel" class="!mb-4">
    <x-slot:meta><span class="text-sm text-bs-muted">Ustawienia projektu dla raportów {{ $typeLabel }}. Dziedziczenie: szablon → projekt → dokument → plansza. Dokumenty i plansze z własnym tłem zachowują swoje wyjątki. Zmiana działa po podglądzie zakresu i potwierdzeniu.</span></x-slot:meta>
  </x-bstorm.page-header>

  <nav aria-label="Typ raportu" class="mb-4 flex gap-1 border-b border-bs-border">
    @foreach (['ux' => 'UX Strategy', 'marketing' => 'Marketing Strategy'] as $key => $title)
      <a href="?typ={{ $key }}" @if ($key === $type) aria-current="page" @endif class="-mb-px inline-flex min-h-11 items-center border-b-2 px-3 font-medium {{ $key === $type ? 'border-bs-accent text-bs-text' : 'border-transparent text-bs-muted' }}">{{ $title }}</a>
    @endforeach
  </nav>

  @if ($formErrors)
    <x-bstorm.state type="error" title="Nie można zastosować ustawień" class="mb-4" live>{{ implode(' ', $formErrors) }}</x-bstorm.state>
  @endif

  @unless ($canEdit)
    <x-bstorm.state type="forbidden" title="Tylko odczyt" class="mb-4">Widzisz ustawienia szablonu projektu. Zmiany wymagają uprawnienia edycji.</x-bstorm.state>
  @endunless

  @if ($preview)
    <section aria-labelledby="bs-th-preview" class="mb-6 rounded-xl border border-bs-info bg-bs-info-soft p-4" data-bs-theme-preview>
      <h2 id="bs-th-preview" class="font-semibold">Podgląd zmiany — jeszcze niezapisane</h2>
      <p class="mt-1 text-sm" data-bs-scope-total="{{ $preview['scope']['total']['changed'] }}">
        Zmieni się {{ $preview['scope']['total']['changed'] }} z {{ $preview['scope']['total']['pages'] }} widocznych plansz w {{ count($preview['scope']['documents']) }} dokumentach; {{ $preview['scope']['total']['exceptions'] }} plansz z własnym tłem zachowa wyjątek.
      </p>
      @if ($preview['scope']['documents'])
        <div class="mt-3 overflow-x-auto">
          <table class="w-full min-w-[36rem] text-left text-sm">
            <caption class="sr-only">Zakres zmiany per dokument</caption>
            <thead><tr class="border-b border-bs-border"><th scope="col" class="py-1 pr-3">Dokument</th><th scope="col" class="py-1 pr-3">Zmienione plansze</th><th scope="col" class="py-1 pr-3">Wyjątki (własne tło)</th><th scope="col" class="py-1 pr-3">Nadpisania dokumentu</th></tr></thead>
            <tbody>
              @foreach ($preview['scope']['documents'] as $d)
                <tr class="border-b border-bs-border last:border-0" data-bs-scope-doc="{{ $d['uuid'] }}">
                  <td class="py-1 pr-3 break-words">{{ $d['title'] }}</td>
                  <td class="py-1 pr-3">{{ $d['changed'] }} / {{ $d['pages'] }}</td>
                  <td class="py-1 pr-3">{{ $d['exceptions'] }}</td>
                  <td class="py-1 pr-3">{{ $d['document_overrides'] ? implode(', ', $d['document_overrides']) . ' (bez zmian — dokument ma własne)' : '—' }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif

      <div class="mt-4 grid gap-4 md:grid-cols-3">
        @foreach ($preview['slides'] as $sample)
          <figure class="min-w-0">
            <div class="overflow-hidden rounded-lg border border-bs-border" aria-hidden="true">{!! $sample['html'] !!}</div>
            <figcaption class="mt-1 text-sm">{{ \App\Brainstormer\Strategy\Theme::SLOTS[$sample['slot']] }} · kontrast {{ number_format($sample['paint']['contrast'], 2, ',', '') }}:1 {{ ['ok' => '✓ AA', 'low' => '⚠ poniżej AA', 'fail' => '✕ za niski'][$sample['paint']['level']] }}</figcaption>
          </figure>
        @endforeach
      </div>

      @if ($canEdit)
        <form method="post" class="mt-4 flex flex-wrap gap-3">
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
          <input type="hidden" name="action" value="apply">
          <input type="hidden" name="lock_version" value="{{ $current['lock'] }}">
          <input type="hidden" name="settings_json" value="{{ $preview['json'] }}">
          <x-bstorm.button type="submit" data-bs-theme-apply>Zastosuj w projekcie</x-bstorm.button>
          <x-bstorm.button :href="'?typ=' . $type" variant="secondary">Odrzuć podgląd</x-bstorm.button>
        </form>
      @endif
    </section>
  @endif

  <form method="post" action="?typ={{ $type }}" class="flex flex-col gap-4" data-bs-theme-form>
    <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
    <input type="hidden" name="action" value="preview">

    <x-bstorm.card>
      <div class="grid gap-4 md:grid-cols-2">
        <x-bstorm.field id="bs-th-preset" name="preset" label="Szablon" type="select" :disabled="! $canEdit"
          :options="['' => 'Domyślny (' . \App\Brainstormer\Strategy\Theme::preset($type, null)['label'] . ')'] + collect($presets)->mapWithKeys(fn ($p) => [$p['id'] => $p['label']])->all()"
          :selected="$form['preset'] ?? ''" :hint="$effective['preset']['description']" />
        <div class="min-w-0 text-sm">
          <p class="font-medium">Źródło bieżących ustawień</p>
          <ul class="mt-1 text-bs-muted">
            @foreach ($effective['source'] as $key => $src)
              <li>{{ ['preset' => 'Szablon', 'cover' => 'Tło okładki', 'content' => 'Tło wnętrza', 'brand.name' => 'Nazwa w stopce', 'brand.footer' => 'Tekst stopki', 'brand.numbering' => 'Numeracja'][$key] ?? $key }}: {{ $sourceLabels[$src] ?? $src }}</li>
            @endforeach
          </ul>
        </div>
      </div>
    </x-bstorm.card>

    @foreach (\App\Brainstormer\Strategy\Theme::SLOTS as $slot => $slotLabel)
      @include('brainstormer.strategy.partials.theme-slot')
    @endforeach

    <fieldset class="min-w-0 rounded-xl border border-bs-border p-4">
      <legend class="px-1 font-semibold">Stopka, branding i numeracja</legend>
      <div class="grid gap-3 md:grid-cols-3">
        <div class="flex min-w-0 flex-col gap-2">
          <x-bstorm.field id="bs-th-brand-name" name="brand[name]" label="Nazwa (maks. 60 znaków)" maxlength="60" :value="$brand['name'] ?? $effective['brand']['name']" :disabled="! $canEdit" />
          <label class="inline-flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="brand[name_inherit]" value="1" @checked(! isset($brand['name'])) @disabled(! $canEdit)> dziedzicz z szablonu</label>
        </div>
        <div class="flex min-w-0 flex-col gap-2">
          <x-bstorm.field id="bs-th-brand-footer" name="brand[footer]" label="Tekst stopki (maks. 120 znaków)" maxlength="120" :value="$brand['footer'] ?? $effective['brand']['footer']" :disabled="! $canEdit" />
          <label class="inline-flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="brand[footer_inherit]" value="1" @checked(! isset($brand['footer'])) @disabled(! $canEdit)> dziedzicz z szablonu</label>
        </div>
        <x-bstorm.field id="bs-th-brand-numbering" name="brand[numbering]" label="Numeracja stron „n / N”" type="select" :disabled="! $canEdit"
          :options="['' => 'Dziedzicz z szablonu', '1' => 'Pokazuj', '0' => 'Ukryj']" :selected="isset($brand['numbering']) ? ($brand['numbering'] ? '1' : '0') : ''" />
      </div>
      <p class="mt-2 text-sm text-bs-muted">Logotypów klienta nie osadzamy w szablonie — nazwa w stopce jest tekstem.</p>
    </fieldset>

    @if ($canEdit)
      <div class="flex flex-wrap gap-3">
        <x-bstorm.button type="submit" data-bs-theme-preview-btn>Podgląd zmian</x-bstorm.button>
      </div>
    @endif
  </form>

  @if ($canEdit && $current['settings'] !== [])
    <form method="post" action="?typ={{ $type }}" class="mt-3">
      <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
      <input type="hidden" name="action" value="preview">
      <input type="hidden" name="cover[mode]" value="inherit">
      <input type="hidden" name="content[mode]" value="inherit">
      <input type="hidden" name="brand[name_inherit]" value="1">
      <input type="hidden" name="brand[footer_inherit]" value="1">
      <x-bstorm.button type="submit" variant="secondary" data-bs-theme-reset>Przywróć dziedziczenie z szablonu (podgląd)</x-bstorm.button>
    </form>
  @endif

  <section id="biblioteka" aria-labelledby="bs-lib-title" class="mt-8">
    <h2 id="bs-lib-title" class="mb-1 text-lg font-semibold">Biblioteka teł projektu</h2>
    <p class="mb-3 text-sm text-bs-muted">Prywatne pliki projektu (PNG, JPEG, WebP, do 10 MB i 8000 px), dostępne tylko dla członków. Obraz użyty w zapisanej rewizji jest do niej przypięty — archiwizacja nie psuje starych rewizji ani eksportów.</p>

    @if ($canEdit)
      <div class="mb-4 grid gap-4 md:grid-cols-2">
        <form method="post" action="{{ $assetBase }}" enctype="multipart/form-data" class="flex flex-col gap-3 bs-glass rounded-bs-card p-4">
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
          <input type="hidden" name="typ" value="{{ $type }}">
          <x-bstorm.field id="bs-lib-file" name="file" label="Plik obrazu" type="file" accept="image/png,image/jpeg,image/webp" required />
          <x-bstorm.field id="bs-lib-label" name="label" label="Opis (opcjonalnie)" maxlength="120" />
          <div><x-bstorm.button type="submit" size="sm">Dodaj do biblioteki</x-bstorm.button></div>
        </form>
        @if ($images)
          <form method="post" action="{{ $assetBase }}/z-materialu" class="flex flex-col gap-3 bs-glass rounded-bs-card p-4">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="typ" value="{{ $type }}">
            <x-bstorm.field id="bs-lib-source" name="version" label="Obraz z materiałów projektu" type="select" :options="collect($images)->mapWithKeys(fn ($i) => [$i['id'] => $i['label']])->all()" />
            <div><x-bstorm.button type="submit" size="sm" variant="secondary">Skopiuj do biblioteki</x-bstorm.button></div>
          </form>
        @endif
      </div>
    @endif

    @if ($library)
      <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ($library as $a)
          <li class="min-w-0 bs-glass rounded-bs-card p-3" data-bs-asset="{{ $a['uuid'] }}">
            <img src="{{ $assetBase }}/{{ $a['uuid'] }}" alt="" loading="lazy" class="aspect-video w-full rounded-lg object-cover">
            <p class="mt-2 break-words text-sm font-medium">{{ $a['label'] ?: 'Obraz' }}</p>
            <p class="text-xs text-bs-muted">{{ $a['width'] }}×{{ $a['height'] }} · {{ size_format((int) $a['bytes']) }}</p>
            @if ($canEdit)
              <form method="post" action="{{ $assetBase }}/{{ $a['uuid'] }}/archiwizuj" class="mt-2">
                <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
                <input type="hidden" name="typ" value="{{ $type }}">
                <x-bstorm.button type="submit" size="sm" variant="ghost">Archiwizuj</x-bstorm.button>
              </form>
            @endif
          </li>
        @endforeach
      </ul>
    @else
      <x-bstorm.state type="empty" title="Brak obrazów tła">Dodaj obraz, aby użyć go jako tła okładki, wnętrza albo pojedynczej planszy.</x-bstorm.state>
    @endif
  </section>
@endsection
