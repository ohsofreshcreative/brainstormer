@extends('brainstormer.layouts.app')

@section('title', 'Realizacje')

{{-- Biblioteka realizacji agencji: dowody wartości do warsztatów koncepcyjnych --}}
@php
  $v = fn ($k) => $old[$k] ?? ($case[$k] ?? '');
@endphp

@section('content')
  <header class="mb-8 flex flex-wrap items-end justify-between gap-4">
    <div>
      <h1 class="text-2xl font-bold md:text-[2rem]">Realizacje</h1>
      <p class="mt-1 text-bs-muted">Przykłady projektów z wynikami — podpowiadają się na warsztatach koncepcyjnych według branży klienta i obszaru potrzeby.</p>
    </div>
    @if ($canManage && ! $editing)
      <x-bstorm.button :href="$baseUrl . '/nowa'"><x-bstorm.icon name="plus" />Dodaj realizację</x-bstorm.button>
    @endif
  </header>

  @if ($flash)
    <x-bstorm.state type="success" :title="$flash" class="mb-6" live />
  @endif

  @if ($editing)
    <p class="mb-4"><a href="{{ $baseUrl }}" class="font-medium text-bs-link hover:underline">← Wszystkie realizacje</a></p>
    <div class="grid items-start gap-6 xl:grid-cols-2">
      @if ($canManage)
        <form method="post" enctype="multipart/form-data" class="bs-glass flex flex-col gap-4 rounded-bs-card p-5">
          <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
          @if (! empty($formErrors['form']))<x-bstorm.state type="error" :title="$formErrors['form']" />@endif
          <x-bstorm.field id="c-title" name="title" label="Nazwa (klient / projekt)" maxlength="190" required :value="$v('title')" :error="$formErrors['title'] ?? null" />
          <div class="grid gap-4 sm:grid-cols-2">
            <x-bstorm.field id="c-industry" name="industry" label="Branża" maxlength="190" :value="$v('industry')" hint="np. wydawnictwo, produkcja tekstyliów, medycyna" />
            <x-bstorm.field id="c-need" name="need" label="Obszar potrzeby" type="select" :options="array_map(fn ($n) => $n[0], $needs)" :selected="$v('need') ?: 'image'" />
          </div>
          <x-bstorm.field id="c-summary" name="summary" label="Jednym zdaniem" type="textarea" rows="2" maxlength="1000" hint="Np. „Trzy obszary działalności w jednej platformie: konferencje, czasopisma i portale edukacyjne.”">{{ $v('summary') }}</x-bstorm.field>
          <div class="grid gap-4 sm:grid-cols-[10rem_1fr]">
            <x-bstorm.field id="c-mv" name="metric_value" label="Wynik" maxlength="40" :value="$v('metric_value')" placeholder="−42%" />
            <x-bstorm.field id="c-ml" name="metric_label" label="Czego dotyczy wynik" maxlength="190" :value="$v('metric_label')" placeholder="mniejszy współczynnik odrzuceń" />
          </div>
          <x-bstorm.field id="c-ch" name="challenge" label="Wyzwanie / sytuacja klienta" type="textarea" rows="3" maxlength="1500" hint="Z czym klient przyszedł, co było problemem.">{{ $v('challenge') }}</x-bstorm.field>
          <div class="grid gap-4 sm:grid-cols-[1fr_8rem]">
            <x-bstorm.field id="c-scope" name="scope" label="Zakres prac" maxlength="500" :value="$v('scope')" placeholder="Strategia, UX, projekt, WordPress, SEO" hint="Oddziel przecinkami." />
            <x-bstorm.field id="c-year" name="year" label="Rok" maxlength="10" :value="$v('year')" placeholder="2025" />
          </div>
          <x-bstorm.field id="c-cg" name="company_gain" label="Co zyskała firma" type="textarea" rows="3" maxlength="1500">{{ $v('company_gain') }}</x-bstorm.field>
          <x-bstorm.field id="c-kg" name="client_gain" label="Co zyskali jej klienci" type="textarea" rows="3" maxlength="1500">{{ $v('client_gain') }}</x-bstorm.field>
          <x-bstorm.field id="c-show" name="show_on_screen" label="Co pokazać na ekranie" type="textarea" rows="2" maxlength="1000" placeholder="Strona główna → trzy działy → portfolio → kontakt partnerski.">{{ $v('show_on_screen') }}</x-bstorm.field>
          <x-bstorm.field id="c-arg" name="argument" label="Argument do rozmowy (tylko dla handlowca)" type="textarea" rows="3" maxlength="1500" hint="Co powiedzieć klientowi przy tej realizacji. Nie pokazuje się w widoku dla klienta.">{{ $v('argument') }}</x-bstorm.field>
          <x-bstorm.field id="c-url" name="url" label="Link do realizacji" type="url" :value="$v('url')" placeholder="https://…" />
          <x-bstorm.field id="c-image" name="image" label="Własny obraz (opcjonalnie)" type="file" accept=".png,.jpg,.jpeg,.webp" :error="$formErrors['image'] ?? null" hint="Bez obrazu aplikacja sama zrobi zrzut strony z linku (16:9). Własny obraz ma pierwszeństwo." />
          @if ($case && $case['snapshot'])
            <div class="flex flex-wrap items-center gap-3">
              <img src="{{ $case['snapshot'] }}" alt="Automatyczny zrzut strony" class="aspect-video w-48 rounded-lg border border-bs-border object-cover object-top">
              <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="refresh_snapshot" value="1" class="size-5"> Odśwież zrzut strony przy zapisie</label>
            </div>
          @endif
          @if ($case && $case['own_image'])
            <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="remove_image" value="1" class="size-5"> Usuń obecny zrzut</label>
          @endif
          <div class="flex flex-wrap items-center justify-between gap-3">
            <x-bstorm.button type="submit">Zapisz realizację</x-bstorm.button>
          </div>
        </form>
      @endif

      <div class="flex flex-col gap-3">
        <h2 class="font-semibold text-bs-muted">Podgląd dla klienta</h2>
        @if ($case)
          @include('brainstormer.cases.card', ['case' => $case])
          @if ($canManage)
            <form method="post" onsubmit="return confirm('Usunąć tę realizację z biblioteki?')">
              <input type="hidden" name="_bstorm_nonce" value="{{ $nonce }}">
              <input type="hidden" name="do" value="delete">
              <button type="submit" class="min-h-11 text-sm text-bs-danger hover:underline">Usuń realizację</button>
            </form>
          @endif
        @else
          <p class="text-bs-muted">Podgląd pojawi się po zapisaniu.</p>
        @endif
      </div>
    </div>
  @elseif ($cases === [])
    <x-bstorm.state type="empty" title="Biblioteka jest pusta">Dodaj pierwszą realizację — z wynikiem i korzyściami, żeby pokazywać ją klientom na warsztatach.</x-bstorm.state>
  @else
    <ul class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
      @foreach ($cases as $c)
        <li>
          <a href="{{ $baseUrl }}/{{ $c['uuid'] }}" class="bs-glass flex h-full flex-col gap-2 rounded-bs-card p-4 hover:border-bs-accent">
            @if ($c['image'])<img src="{{ $c['image'] }}" alt="" loading="lazy" class="aspect-[16/9] w-full rounded-lg object-cover object-top">@endif
            <span class="text-xs font-semibold uppercase tracking-wider text-bs-link">{{ $c['need_label'] }}@if ($c['industry']) · {{ $c['industry'] }}@endif</span>
            <span class="text-lg font-semibold">{{ $c['title'] }}</span>
            @if ($c['metric_value'])<span class="text-bs-muted"><strong class="text-bs-text">{{ $c['metric_value'] }}</strong> · {{ $c['metric_label'] }}</span>@endif
          </a>
        </li>
      @endforeach
    </ul>
  @endif
@endsection
