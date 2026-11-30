@extends('brainstormer.layouts.app')

@section('title', 'Odłożony zapis · ' . $item['title'])

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4"><a href="{{ $knowledgeBase }}/{{ $item['uuid'] }}" class="inline-flex min-h-11 items-center text-bs-link underline underline-offset-2">← Wróć do wpisu</a></p>

  @if ($pending['resolved_at'])
    <x-bstorm.state type="empty" title="Odłożony zapis został rozstrzygnięty" class="mb-6">
      Decyzja: {{ $pending['resolution'] === 'applied' ? 'zastosowany jako nowa rewizja' : 'odrzucony' }} ({{ get_date_from_gmt($pending['resolved_at'], 'Y-m-d H:i') }}). Treść pozostaje w historii audytu.
    </x-bstorm.state>
  @else
    <x-bstorm.state type="stale" title="Konflikt zapisu — nic nie zostało nadpisane" class="mb-6">
      Ktoś zapisał zmiany po otwarciu przez Ciebie formularza{{ $base ? ' (edytowałeś/aś rewizję ' . $base['revision_no'] . ')' : '' }}. Twoja wersja została zachowana jako odłożona.
      Porównaj ją z bieżącą rewizją {{ $item['revision_no'] }} i zdecyduj: zapisz jako nową rewizję albo odrzuć.
    </x-bstorm.state>
  @endif

  @if (! empty($formErrors['form']))
    <x-bstorm.state type="error" title="Nie zapisano" class="mb-6" live>{{ $formErrors['form'] }}</x-bstorm.state>
  @endif

  <x-bstorm.card title="Bieżąca rewizja {{ $item['revision_no'] }} → Twoja odłożona wersja">
    @include('brainstormer.knowledge.partials.revision-diff', ['labelA' => 'Bieżąca rewizja ' . $item['revision_no'], 'labelB' => 'Twoja wersja'])

    @if (! $pending['resolved_at'] && $canEdit)
      <div class="mt-6 flex flex-wrap gap-3 border-t border-bs-border pt-4">
        <form method="post">
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
          <input type="hidden" name="lock_version" value="{{ $item['lock_version'] }}">
          <input type="hidden" name="do" value="apply">
          <x-bstorm.button type="submit">Zapisz moją wersję jako rewizję {{ $item['revision_no'] + 1 }}</x-bstorm.button>
        </form>
        <form method="post">
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
          <input type="hidden" name="do" value="discard">
          <x-bstorm.button type="submit" variant="secondary">Odrzuć moją wersję</x-bstorm.button>
        </form>
      </div>
      <p class="mt-3 text-sm text-bs-muted">Zapis tworzy nową rewizję do przeglądu — bieżąca rewizja {{ $item['revision_no'] }} pozostaje w historii.</p>
    @endif
  </x-bstorm.card>
@endsection
