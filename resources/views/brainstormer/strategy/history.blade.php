@extends('brainstormer.layouts.app')

@section('title', 'Historia · ' . $doc['title'])

@php
  $docBase = $strategyBase . '/' . $doc['uuid'];
  $titles = \App\Brainstormer\Strategy\Template::titles(\App\Brainstormer\Strategy\Template::get($doc['type'], (int) $doc['template_version']));
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <p class="mb-4 text-sm"><a href="{{ $docBase }}" class="text-bs-link underline underline-offset-2">← {{ $doc['title'] }}</a></p>

  <x-bstorm.page-header title="Historia rewizji" :eyebrow="$typeLabel" class="!mb-4">
    <x-slot:meta><span class="text-sm text-bs-muted">Rewizje są niemutowalne (pełna treść + SHA-256). Bieżąca: r{{ $doc['revision_no'] }}. Otwórz rewizję, aby ją przejrzeć lub przywrócić jako nową. <a href="{{ $docBase }}/edytor" class="text-bs-link underline underline-offset-2">Edytor plansz</a></span></x-slot:meta>
  </x-bstorm.page-header>

  <x-bstorm.card>
    <div class="overflow-x-auto">
      <table class="w-full min-w-[40rem] text-left text-sm">
        <caption class="sr-only">Rewizje dokumentu {{ $doc['title'] }}</caption>
        <thead>
          <tr class="border-b border-bs-border">
            <th scope="col" class="py-2 pr-3">Rewizja</th>
            <th scope="col" class="py-2 pr-3">Pochodzenie</th>
            <th scope="col" class="py-2 pr-3">Zmienione sekcje</th>
            <th scope="col" class="py-2 pr-3">Snapshot</th>
            <th scope="col" class="py-2 pr-3">Autor i data</th>
          </tr>
        </thead>
        <tbody>
          @foreach ($revisions as $r)
            <tr class="border-b border-bs-border align-top last:border-0">
              <td class="py-2 pr-3"><a href="{{ $docBase }}/historia/{{ $r['revision_no'] }}" class="font-medium text-bs-link underline underline-offset-2">r{{ $r['revision_no'] }}</a>@if ((int) $r['revision_no'] === (int) $doc['revision_no']) <span class="text-bs-muted">(bieżąca)</span>@endif</td>
              <td class="py-2 pr-3 break-words">{{ \App\Brainstormer\Strategy\DocumentService::ORIGINS[$r['origin']] ?? $r['origin'] }}<br><span class="text-bs-muted">{{ $r['change_note'] }}</span></td>
              <td class="py-2 pr-3 break-words">{{ implode(', ', array_map(fn ($k) => $titles[$k] ?? $k, array_filter(explode(',', $r['sections_changed'])))) }}</td>
              <td class="py-2 pr-3 break-words">{{ $r['snapshot_label'] ?? '—' }}</td>
              <td class="py-2 pr-3 break-words">{{ $r['author'] }}<br><span class="text-bs-muted">{{ get_date_from_gmt($r['created_at'], 'Y-m-d H:i') }}</span></td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </x-bstorm.card>
@endsection
