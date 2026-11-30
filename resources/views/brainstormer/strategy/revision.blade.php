@extends('brainstormer.layouts.app')

@section('title', 'Rewizja r' . $revision['revision_no'] . ' · ' . $doc['title'])

@php
  $docBase = $strategyBase . '/' . $doc['uuid'];
  $content = $revision['content_data'];
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4 text-sm"><a href="{{ $docBase }}/historia" class="text-bs-link underline underline-offset-2">← Historia rewizji</a></p>

  <x-bstorm.page-header :title="'Rewizja r' . $revision['revision_no'] . ' (tylko odczyt)'" :eyebrow="$doc['title']" class="!mb-4">
    <x-slot:meta>
      <span class="text-sm text-bs-muted">{{ \App\Brainstormer\Strategy\DocumentService::ORIGINS[$revision['origin']] ?? $revision['origin'] }} · {{ get_date_from_gmt($revision['created_at'], 'Y-m-d H:i') }}</span>
      @if ($revision['intact'])
        <span class="text-sm text-bs-success"><span aria-hidden="true">✓ </span>Suma SHA-256 zgodna</span>
      @else
        <span class="text-sm text-bs-danger"><span aria-hidden="true">✕ </span>Suma SHA-256 niezgodna — zapis rewizji naruszony</span>
      @endif
    </x-slot:meta>
  </x-bstorm.page-header>

  @if (! empty($formErrors['form']))
    <x-bstorm.state type="error" title="Nie przywrócono rewizji" class="mb-4" live>{{ $formErrors['form'] }}</x-bstorm.state>
  @endif

  @if ($canEdit && (int) $revision['revision_no'] !== (int) $doc['revision_no'])
    <form method="post" action="{{ $docBase }}/historia/{{ $revision['revision_no'] }}/przywroc" class="mb-6 flex flex-wrap items-center gap-3 bs-glass rounded-bs-card p-4" data-bs-restore>
      <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
      <input type="hidden" name="lock_version" value="{{ $doc['lock_version'] }}">
      <p class="min-w-0 flex-1 text-sm">Przywrócenie tworzy <strong>nową rewizję</strong> r{{ (int) $doc['revision_no'] + 1 }} z treścią r{{ $revision['revision_no'] }}. Bieżąca r{{ $doc['revision_no'] }} i cała historia pozostają bez zmian.</p>
      <x-bstorm.button type="submit">Przywróć jako nową rewizję</x-bstorm.button>
    </form>
  @endif

  <div class="flex flex-col gap-6">
    @foreach ($content['sections'] as $section)
      @include('brainstormer.strategy.partials.section', ['section' => $section, 'readonly' => true, 'sectionHeading' => 'h2', 'stale' => [], 'docBase' => $docBase, 'templateSection' => \App\Brainstormer\Strategy\Template::section($template, $section['key'])])
    @endforeach
  </div>
@endsection
