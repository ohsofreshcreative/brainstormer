@extends('brainstormer.layouts.app')

@section('title', $typeLabel . ' · ' . $project['name'])

@section('content')
  @include('brainstormer.projects.partials.header')

  <div class="mb-6 max-w-3xl text-bs-muted">
    <p>Raport {{ $typeLabel }} powstaje z zatwierdzonego snapshotu wspólnej wiedzy, niezależnie od drugiego raportu strategii. Szablon {{ $template['label'] }} v{{ $template['version'] }} ma {{ count($template['sections']) }} sekcji; ich treść proponuje AI albo uzupełniasz ją ręcznie — do raportu trafia wyłącznie to, co zaakceptujesz.</p>
  </div>

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,24rem)]">
    <x-bstorm.card :title="$typePlural . ' w projekcie'">
      @if ($documents)
        <ul class="flex flex-col divide-y divide-bs-border">
          @foreach ($documents as $d)
            <li class="flex min-w-0 flex-wrap items-start justify-between gap-2 py-3">
              <div class="min-w-0">
                <a href="{{ $strategyBase }}/{{ $d['uuid'] }}" class="break-words font-medium text-bs-link underline underline-offset-2">{{ $d['title'] }}</a>
                <p class="break-words text-sm text-bs-muted">Rewizja {{ $d['revision_no'] }} · snapshot „{{ $d['snapshot_label'] }}” · szablon {{ $d['template_id'] }}@v{{ $d['template_version'] }} · {{ $d['author'] }}, {{ get_date_from_gmt($d['updated_at'], 'Y-m-d H:i') }}</p>
              </div>
              <x-bstorm.status :status="$d['status']" />
            </li>
          @endforeach
        </ul>
      @else
        <x-bstorm.state type="empty" :title="'Brak ' . $typeGen">Utwórz raport ze snapshotu wiedzy. {{ $typeOther }}</x-bstorm.state>
      @endif
    </x-bstorm.card>

    <x-bstorm.card :title="'Nowy ' . $typeOne">
      @if (! $snapshots)
        <x-bstorm.state type="empty" title="Brak snapshotu wiedzy">
          Raport powstaje wyłącznie z zatwierdzonej wiedzy. Utwórz snapshot w <a href="{{ $projectBase }}/wiedza/snapshoty" class="font-medium text-bs-link underline underline-offset-2">Wiedza → Snapshoty</a> albo snapshot do strategii w <a href="{{ $projectBase }}/synteza" class="font-medium text-bs-link underline underline-offset-2">Syntezie</a>.
        </x-bstorm.state>
      @elseif (! $canEdit)
        <p class="text-sm text-bs-muted">Tworzenie raportu wymaga roli edytora.</p>
      @else
        <form method="post" action="{{ $strategyBase }}" class="flex flex-col gap-4">
          <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
          <input type="hidden" name="request_token" value="{{ $requestToken }}">
          <x-bstorm.field :id="$docType . '-snapshot'" name="snapshot" label="Snapshot wiedzy" type="select" required
            :options="collect($snapshots)->mapWithKeys(fn ($s) => [$s['uuid'] => (($s['purpose'] ?? '') === 'strategy' ? '◆ do strategii · ' : '') . $s['label'] . ' · ' . get_date_from_gmt($s['created_at'], 'Y-m-d H:i') . ' · wpisów: ' . $s['item_count']])->all()"
            :selected="$old['snapshot']" :error="$formErrors['snapshot'] ?? null"
            hint="Snapshot do strategii zawiera też listę braków i sprzeczności z syntezy." />
          <x-bstorm.field :id="$docType . '-title'" name="title" label="Tytuł raportu (opcjonalnie)" maxlength="190" :value="$old['title']" :error="$formErrors['title'] ?? null" />
          <div><x-bstorm.button type="submit">Utwórz {{ $typeOne }}</x-bstorm.button></div>
        </form>
      @endif
    </x-bstorm.card>
  </div>
@endsection
