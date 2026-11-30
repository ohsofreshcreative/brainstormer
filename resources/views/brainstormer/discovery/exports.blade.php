@extends('brainstormer.layouts.app')

@section('title', 'Eksport · ' . $session['title'])

@php
  $sessionBase = $projectBase . '/discovery/' . $session['uuid'];
  $noSection = \App\Brainstormer\Discovery\ExportService::NO_SECTION;
  $counts = collect($questions)->countBy(fn ($q) => $q['section_uuid'] ?? $noSection);
  $options = collect($sections)->mapWithKeys(fn ($s) => [$s['uuid'] => $s['title']])->all();
  if ($counts->has($noSection)) { $options[$noSection] = 'Bez sekcji'; }
  $chosen = $old['sections'] ?? array_keys($options);
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')
  @include('brainstormer.discovery.partials.session-nav', ['sessionTab' => 'eksport'])

  <p class="mb-6 max-w-3xl text-bs-muted">
    Eksport to niezmienny snapshot zatwierdzonego zestawu pytań (format <code>brainstormer.discovery.v1</code>) ze stałymi identyfikatorami pytań i odpowiedzi,
    numerem wersji i sumą SHA-256. Zawiera wyłącznie wybrany zakres. Nic nie jest wysyłane automatycznie — plik pobierasz ręcznie. Wymiana z boardem FigJam ma osobny plik w zakładce <a href="{{ $sessionBase }}/figjam" class="text-bs-link underline underline-offset-2">FigJam</a>.
  </p>

  @if (! empty($formErrors['sections']))
    <x-bstorm.state type="error" title="Nie przygotowano eksportu" class="mb-6" live>{{ $formErrors['sections'] }}</x-bstorm.state>
  @endif

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <x-bstorm.card title="Snapshoty eksportu">
      @if ($exports)
        <div class="relative overflow-x-auto">
          <table class="w-full min-w-[32rem] text-left text-sm">
            <caption class="sr-only">Eksporty sesji — od najnowszego</caption>
            <thead class="text-bs-muted"><tr><th scope="col" class="py-2 pr-3 font-medium">Wersja</th><th scope="col" class="py-2 pr-3 font-medium">Zakres</th><th scope="col" class="py-2 pr-3 font-medium">Utworzono</th><th scope="col" class="py-2 font-medium">Plik</th></tr></thead>
            <tbody class="divide-y divide-bs-border">
              @foreach ($exports as $e)
                @php $scope = json_decode($e['scope'], true) ?: []; @endphp
                <tr>
                  <td class="py-2 pr-3"><a href="{{ $sessionBase }}/eksport/{{ $e['uuid'] }}" class="font-medium text-bs-link underline underline-offset-2">v{{ $e['version_no'] }}</a><span class="block text-bs-muted">zestaw v{{ $e['set_version'] }}</span></td>
                  <td class="py-2 pr-3">{{ $e['question_count'] }} pytań · sekcji {{ count($scope['sections'] ?? []) }}{{ ! empty($scope['include_answers']) ? ' · z odpowiedziami' : '' }}</td>
                  <td class="py-2 pr-3">{{ get_date_from_gmt($e['created_at'], 'Y-m-d H:i') }}<span class="block text-bs-muted">{{ $e['author'] }}</span></td>
                  <td class="py-2"><a href="{{ $sessionBase }}/eksport/{{ $e['uuid'] }}/pobierz" class="text-bs-link underline underline-offset-2">Pobierz JSON<span class="sr-only"> wersji {{ $e['version_no'] }}</span></a></td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @else
        <x-bstorm.state type="empty" title="Brak eksportów">Przygotuj pierwszy snapshot po zatwierdzeniu zestawu pytań.</x-bstorm.state>
      @endif
    </x-bstorm.card>

    <x-bstorm.card title="Przygotuj eksport">
      @if (! $canEdit)
        <p class="text-sm text-bs-muted">Przygotowanie eksportu wymaga roli edytora. Gotowe pliki możesz pobrać z listy.</p>
      @elseif (! $session['set_approved'])
        <x-bstorm.state type="partial" title="Zestaw niezatwierdzony">
          Eksport przygotowuje się wyłącznie z zatwierdzonego zestawu pytań. <a href="{{ $sessionBase }}" class="font-medium text-bs-link underline underline-offset-2">Zatwierdź zestaw</a>
        </x-bstorm.state>
      @elseif (! $options)
        <x-bstorm.state type="empty" title="Brak pytań w zestawie">Zestaw nie zawiera pytań do eksportu.</x-bstorm.state>
      @else
        <form method="post" class="flex flex-col gap-4" novalidate>
          @include('brainstormer.discovery.partials.set-fields')
          <fieldset class="min-w-0" aria-describedby="exp-sections-hint">
            <legend class="mb-1 font-medium">Zakres: sekcje</legend>
            <p id="exp-sections-hint" class="mb-2 text-sm text-bs-muted">Eksport zawiera tylko pytania z zestawu w zaznaczonych sekcjach.</p>
            @foreach ($options as $uuid => $label)
              <label class="flex min-h-11 items-center gap-3">
                <input type="checkbox" name="sections[]" value="{{ $uuid }}" class="size-5 shrink-0" @checked(in_array($uuid, $chosen, true))>
                <span class="min-w-0 break-words">{{ $label }} <span class="text-bs-muted">({{ $counts[$uuid] ?? 0 }})</span></span>
              </label>
            @endforeach
          </fieldset>
          <fieldset>
            <legend class="mb-1 font-medium">Zawartość</legend>
            <label class="flex min-h-11 items-center gap-3"><input type="checkbox" name="include_answers" value="1" class="size-5 shrink-0" @checked($old['include_answers'] ?? false)> Dołącz bieżące odpowiedzi</label>
            <label class="flex min-h-11 items-center gap-3"><input type="checkbox" name="include_help" value="1" class="size-5 shrink-0" @checked($old['include_help'] ?? false)> Dołącz notatki dla prowadzącego</label>
          </fieldset>
          <div><x-bstorm.button type="submit">Przygotuj snapshot</x-bstorm.button></div>
        </form>
      @endif
    </x-bstorm.card>
  </div>
@endsection
