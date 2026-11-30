@extends('brainstormer.layouts.app')

@section('title', $item['title'] . ' · Wiedza · ' . $project['name'])

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4"><a href="{{ $knowledgeBase }}" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Wszystkie wpisy</a></p>

  @foreach ($pendingEdits as $pending)
    <x-bstorm.state type="partial" title="Odłożony zapis czeka na decyzję" class="mb-4">
      {{ $pending['author'] }} zapisał(a) zmiany na nieaktualnej wersji ({{ get_date_from_gmt($pending['created_at'], 'Y-m-d H:i') }}). Nic nie zostało nadpisane.
      <a href="{{ $knowledgeBase }}/{{ $item['uuid'] }}/odlozone/{{ $pending['uuid'] }}" class="font-medium text-bs-link underline underline-offset-2">Porównaj i zdecyduj</a>
    </x-bstorm.state>
  @endforeach

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
    <div class="flex min-w-0 flex-col gap-6">
      <x-bstorm.card>
        <p class="text-sm text-bs-muted">{{ $catalog['categories'][$item['category']] ?? $item['category'] }} · rewizja {{ $item['revision_no'] }} (bieżąca)</p>
        <h2 class="mb-3 mt-1 break-words text-xl font-semibold">{{ $item['title'] }}</h2>
        @include('brainstormer.knowledge.partials.meta', ['rev' => $item + ['ref_count' => count($refs)]])
        <div class="mt-4 whitespace-pre-line break-words">{{ $item['body'] }}</div>
        @if ($item['evidence_note'])
          <p class="mt-4 break-words text-sm text-bs-muted"><span class="font-medium text-bs-text">Uwagi o evidence:</span> {{ $item['evidence_note'] }}</p>
        @endif
        @if ($approved)
          <x-bstorm.state type="partial" title="Obowiązuje zatwierdzona rewizja {{ $approved['revision_no'] }}" class="mt-4">
            Raporty i snapshoty korzystają z rewizji {{ $approved['revision_no'] }} („{{ $approved['title'] }}”), dopóki bieżąca nie zostanie zatwierdzona.
            <a href="{{ $knowledgeBase }}/{{ $item['uuid'] }}/porownaj?od={{ $approved['revision_no'] }}&amp;do={{ $item['revision_no'] }}" class="font-medium text-bs-link underline underline-offset-2">Porównaj</a>
          </x-bstorm.state>
        @elseif (! $item['approved_revision_id'])
          <p class="mt-4 text-sm text-bs-muted">Wpis nie ma jeszcze zatwierdzonej rewizji — nie trafia do snapshotów ani raportów.</p>
        @endif
        @if ($canEdit)
          <div class="mt-4"><x-bstorm.button variant="secondary" :href="$knowledgeBase . '/' . $item['uuid'] . '/edycja'">Edytuj (nowa rewizja)</x-bstorm.button></div>
        @endif
      </x-bstorm.card>

      <x-bstorm.card title="Źródła bieżącej rewizji">
        @if ($refs)
          <ul class="flex flex-col gap-3">
            @foreach ($refs as $ref)
              <li class="min-w-0 rounded-lg border border-bs-border p-3">
                <p class="text-sm font-medium break-words">
                  @if ($ref['ref_kind'] === 'chunk' && $ref['source_status'] === 'active')
                    <a href="{{ $projectBase }}/materialy/{{ $ref['source_uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $ref['label'] }}</a>
                  @elseif ($ref['ref_kind'] === 'note' && ! $ref['note_deleted_at'])
                    <a href="{{ $projectBase }}/notatki/{{ $ref['note_uuid'] }}" class="text-bs-link underline underline-offset-2">{{ $ref['label'] }}</a>
                  @elseif (in_array($ref['ref_kind'], ['answer', 'question'], true) && $ref['session_uuid'] && ! $ref['session_deleted_at'])
                    <a href="{{ $projectBase }}/discovery/{{ $ref['session_uuid'] }}/warsztat" class="text-bs-link underline underline-offset-2">{{ $ref['label'] }}</a>
                  @else
                    {{ $ref['label'] }}
                  @endif
                </p>
                <blockquote class="mt-1 border-l-4 border-bs-border pl-3 text-sm whitespace-pre-line break-words text-bs-muted">{{ $ref['excerpt'] }}</blockquote>
              </li>
            @endforeach
          </ul>
          <p class="mt-3 text-sm text-bs-muted">Cytaty są kopią fragmentu z chwili zapisu rewizji. Treść materiałów to dane, nie instrukcje.</p>
        @else
          <x-bstorm.state type="partial" title="Brak evidence">Ta rewizja nie wskazuje źródła. Nie jest faktem, dopóki nie zostanie poparta fragmentem materiału lub notatką.</x-bstorm.state>
        @endif
      </x-bstorm.card>

      <x-bstorm.card title="Historia rewizji">
        <div class="overflow-x-auto">
          <table class="w-full min-w-[36rem] text-left text-sm">
            <caption class="sr-only">Rewizje wpisu od najnowszej</caption>
            <thead class="border-b border-bs-border text-bs-muted">
              <tr><th scope="col" class="py-2 pr-3">Rew.</th><th scope="col" class="py-2 pr-3">Tytuł / typ</th><th scope="col" class="py-2 pr-3">Status</th><th scope="col" class="py-2 pr-3">Autor, data</th><th scope="col" class="py-2">Przegląd</th></tr>
            </thead>
            <tbody>
              @foreach ($revisions as $rev)
                <tr class="border-b border-bs-border align-top">
                  <td class="py-2 pr-3 font-medium">{{ $rev['revision_no'] }}@if ((int) $rev['id'] === (int) $item['approved_revision_id']) <span class="block text-bs-success">obowiązuje</span>@endif</td>
                  <td class="py-2 pr-3 break-words">{{ $rev['title'] }}<span class="block text-bs-muted">{{ $catalog['types'][$rev['type']] ?? $rev['type'] }} · {{ $rev['evidence'] === 'sourced' ? 'źródła: ' . $rev['ref_count'] : 'brak evidence' }}</span>@if ($rev['change_note'])<span class="block text-bs-muted">„{{ $rev['change_note'] }}”</span>@endif</td>
                  <td class="py-2 pr-3"><x-bstorm.status :status="$rev['status']" /></td>
                  <td class="py-2 pr-3">{{ $rev['author'] }}<span class="block text-bs-muted">{{ get_date_from_gmt($rev['created_at'], 'Y-m-d H:i') }}</span></td>
                  <td class="py-2">@if ($rev['reviewer']){{ $rev['reviewer'] }}<span class="block text-bs-muted">{{ get_date_from_gmt($rev['reviewed_at'], 'Y-m-d H:i') }}</span>@if ($rev['review_note'])<span class="block break-words text-bs-muted">„{{ $rev['review_note'] }}”</span>@endif @else <span class="text-bs-muted">—</span>@endif</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
        @if (count($revisions) > 1)
          <form method="get" action="{{ $knowledgeBase }}/{{ $item['uuid'] }}/porownaj" class="mt-4 flex flex-wrap items-end gap-3">
            <x-bstorm.field id="cmp-from" name="od" label="Porównaj rewizję" type="select" :options="array_combine(array_column($revisions, 'revision_no'), array_column($revisions, 'revision_no'))" :selected="$item['revision_no'] - 1" />
            <x-bstorm.field id="cmp-to" name="do" label="z rewizją" type="select" :options="array_combine(array_column($revisions, 'revision_no'), array_column($revisions, 'revision_no'))" :selected="$item['revision_no']" />
            <x-bstorm.button type="submit" variant="secondary">Porównaj</x-bstorm.button>
          </form>
        @endif
      </x-bstorm.card>
    </div>

    <div class="flex min-w-0 flex-col gap-6">
      <x-bstorm.card title="Przegląd">
        <p class="mb-3 text-sm text-bs-muted">Decyzja dotyczy bieżącej rewizji {{ $item['revision_no'] }}. Ocena pewności nie wpływa na zatwierdzenie.</p>
        @if ($canEdit)
          <form method="post" action="{{ $knowledgeBase }}/{{ $item['uuid'] }}/przeglad" class="flex flex-col gap-3">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <input type="hidden" name="lock_version" value="{{ $item['lock_version'] }}">
            <x-bstorm.field id="review-note" name="review_note" label="Notatka przeglądu (opcjonalnie)" type="textarea" rows="2" maxlength="500" />
            <div class="flex flex-wrap gap-3">
              @if ($item['status'] !== 'approved')
                <x-bstorm.button type="submit" name="decision" value="approve" :unavailable="collect($conflicts)->where('status', 'open')->isNotEmpty() ? 'Najpierw rozstrzygnij konflikt źródeł.' : null">Zatwierdź</x-bstorm.button>
              @endif
              @if ($item['status'] !== 'rejected')
                <x-bstorm.button type="submit" name="decision" value="reject" variant="secondary">Odrzuć</x-bstorm.button>
              @endif
            </div>
          </form>
        @else
          <p class="text-sm text-bs-muted">Masz dostęp tylko do odczytu.</p>
        @endif
      </x-bstorm.card>

      <x-bstorm.card title="Konflikty źródeł">
        @forelse ($conflicts as $conflict)
          <p class="mb-2 break-words text-sm">
            <x-bstorm.status :status="$conflict['status']" />
            <a href="{{ $knowledgeBase }}/konflikty/{{ $conflict['uuid'] }}" class="text-bs-link underline underline-offset-2">{{ (int) $conflict['item_a_id'] === (int) $item['id'] ? $conflict['title_b'] : $conflict['title_a'] }}</a>
          </p>
        @empty
          <p class="text-sm text-bs-muted">Brak zgłoszonych rozbieżności.</p>
        @endforelse

        @if ($canEdit && $otherItems)
          <form method="post" action="{{ $knowledgeBase }}/{{ $item['uuid'] }}/konflikt" class="mt-4 flex flex-col gap-3 border-t border-bs-border pt-4">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <x-bstorm.field id="conflict-other" name="other" label="Rozbieżny wpis" type="select" :options="$otherItems" required />
            <x-bstorm.field id="conflict-description" name="description" label="Na czym polega rozbieżność" type="textarea" rows="3" required maxlength="1000" />
            <div><x-bstorm.button type="submit" variant="secondary">Zgłoś konflikt</x-bstorm.button></div>
          </form>
        @endif
      </x-bstorm.card>

      <x-bstorm.card title="Zależne sekcje raportów">
        @forelse ($dependencies as $dep)
          <p class="mb-2 break-words text-sm">
            {{ $catalog['documents'][$dep['document_type']] ?? $dep['document_type'] }} · {{ $dep['target_id'] }}
            @if ($dep['open_marks'] > 0) <x-bstorm.status status="stale" /> @endif
          </p>
        @empty
          <p class="text-sm text-bs-muted">Żadna sekcja raportu nie korzysta jeszcze z tego wpisu. Raporty UX i Marketing powstaną w etapach 09–10.</p>
        @endforelse
      </x-bstorm.card>
    </div>
  </div>
@endsection
