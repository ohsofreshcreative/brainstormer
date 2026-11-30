@extends('brainstormer.layouts.app')

@section('title', 'Synteza Discovery · ' . $project['name'])

@section('content')
  @include('brainstormer.projects.partials.header')

  <div class="mb-6 max-w-3xl text-bs-muted">
    <p>Synteza zamienia odpowiedzi z Discovery (wpisane w aplikacji i zaimportowane z FigJam) w propozycje wpisów wiedzy. Każda propozycja wskazuje pytanie, wersję odpowiedzi i — dla importu — node FigJam. Treść propozycji to dosłowna odpowiedź: synteza niczego nie dopowiada, a odpowiedzi pozostają bez zmian.</p>
    <ul class="mt-3 list-disc space-y-1 pl-5">
      <li><strong class="text-bs-text">Fakt</strong> — odpowiedź od klienta, z warsztatu lub z FigJam (źródłem jest wersja odpowiedzi).</li>
      <li><strong class="text-bs-text">Hipoteza</strong> — ustalenie zespołu, kopia z innej sesji, nieznane źródło albo odpowiedź, której przeczy inna sesja.</li>
      <li><strong class="text-bs-text">Brak</strong> — pytanie bez odpowiedzi lub „nie wiadomo”; nigdy nie staje się faktem. Do każdego braku i sprzeczności powstaje pytanie uzupełniające.</li>
    </ul>
  </div>

  <x-bstorm.state type="unconfigured" title="FigJam: wymiana plikowa, live niezweryfikowana" class="mb-6">
    Synteza działa także bez FigJam — wystarczą odpowiedzi wpisane w aplikacji. Odpowiedzi z importu pliku FigJam (etap 07) są oznaczone node ID; round-trip na prawdziwym boardzie nie został jeszcze potwierdzony.
  </x-bstorm.state>

  <x-bstorm.card title="Nowa synteza" class="mb-6">
    @if (! empty($formErrors['sessions']))
      <x-bstorm.state type="error" title="Nie utworzono syntezy" class="mb-4" live>{{ $formErrors['sessions'] }}</x-bstorm.state>
    @endif

    @if (! $sessions)
      <x-bstorm.state type="empty" title="Brak sesji Discovery">
        Utwórz sesję i zbierz odpowiedzi: <a href="{{ $projectBase }}/discovery" class="font-medium text-bs-link underline underline-offset-2">Discovery</a>.
      </x-bstorm.state>
    @elseif (! $canEdit)
      <p class="text-sm text-bs-muted">Uruchomienie syntezy wymaga roli edytora. Poniżej widzisz dotychczasowe syntezy.</p>
    @else
      <form method="post" action="{{ $synthesisBase }}" class="flex flex-col gap-4">
        <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
        <input type="hidden" name="request_token" value="{{ $requestToken }}">
        <fieldset aria-describedby="syn-sessions-hint">
          <legend class="font-medium">Sesje do syntezy</legend>
          <p id="syn-sessions-hint" class="text-sm text-bs-muted">Bez zaznaczenia — wszystkie sesje projektu. Odpowiedzi „nie dotyczy” i pytania spoza zestawu są pomijane.</p>
          <ul class="mt-2 flex flex-col gap-1">
            @foreach ($sessions as $s)
              <li>
                <label class="inline-flex min-h-11 items-center gap-2">
                  <input type="checkbox" name="sessions[]" value="{{ $s['uuid'] }}" @checked(in_array($s['uuid'], $selectedSessions, true))>
                  <span class="break-words">{{ $s['title'] }} <span class="text-sm text-bs-muted">· pytań {{ $s['question_count'] }}, z odpowiedzią {{ $s['answered_count'] }}</span></span>
                </label>
              </li>
            @endforeach
          </ul>
        </fieldset>
        <div><x-bstorm.button type="submit">Utwórz syntezę</x-bstorm.button></div>
      </form>
    @endif
  </x-bstorm.card>

  <x-bstorm.card title="Dotychczasowe syntezy">
    @if (! $runs)
      <x-bstorm.state type="empty" title="Jeszcze nie utworzono syntezy">Po utworzeniu propozycje pojawią się do przeglądu — nic nie trafia do wiedzy bez decyzji recenzenta.</x-bstorm.state>
    @else
      <div class="overflow-x-auto">
        <table class="w-full min-w-[36rem] text-left">
          <caption class="sr-only">Syntezy Discovery</caption>
          <thead class="text-sm text-bs-muted">
            <tr><th scope="col" class="py-2 pr-4">Synteza</th><th scope="col" class="py-2 pr-4">Utworzona</th><th scope="col" class="py-2 pr-4">Propozycje</th><th scope="col" class="py-2">Do przeglądu</th></tr>
          </thead>
          <tbody>
            @foreach ($runs as $r)
              <tr class="border-t border-bs-border">
                <td class="py-2 pr-4"><a href="{{ $synthesisBase }}/{{ $r['uuid'] }}" class="inline-flex min-h-11 items-center font-mono text-bs-link underline underline-offset-2">{{ substr($r['uuid'], 0, 8) }}</a></td>
                <td class="py-2 pr-4">{{ get_date_from_gmt($r['created_at'], 'Y-m-d H:i') }} · {{ $r['author'] }}</td>
                <td class="py-2 pr-4">{{ $r['proposal_count'] }}</td>
                <td class="py-2">{{ $r['counts']['status']['pending'] ?? 0 }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  </x-bstorm.card>
@endsection
