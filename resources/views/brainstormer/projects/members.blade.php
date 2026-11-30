@extends('brainstormer.layouts.app')

@section('title', 'Członkowie · ' . $project['name'])

@php
  $roleLabels = ['owner' => 'Właściciel', 'editor' => 'Edytor', 'viewer' => 'Odczyt'];
@endphp

@section('content')
  @include('brainstormer.projects.partials.header')

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
    <x-bstorm.card title="Członkowie projektu">
      <p class="mb-4 text-sm text-bs-muted">Rola w projekcie nie rozszerza uprawnień konta: konto „tylko odczyt” zawsze ma tylko odczyt.</p>
      <ul class="flex flex-col divide-y divide-bs-border">
        @foreach ($members as $member)
          <li class="flex flex-wrap items-center justify-between gap-3 py-3">
            <span class="min-w-0">
              <span class="block break-words font-medium">{{ $member['display_name'] }}</span>
              <span class="block text-sm text-bs-muted">{{ $member['user_login'] }}</span>
            </span>
            @if ($canManage && $project['status'] === 'active')
              <span class="flex flex-wrap items-end gap-2">
                <form method="post" class="flex flex-wrap items-end gap-2">
                  <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
                  <input type="hidden" name="user_id" value="{{ $member['user_id'] }}">
                  <label class="sr-only" for="role-{{ $member['user_id'] }}">Rola: {{ $member['display_name'] }}</label>
                  <select id="role-{{ $member['user_id'] }}" name="role" class="min-h-11 rounded-lg border border-bs-border-strong bg-bs-surface px-3">
                    @foreach ($roleLabels as $value => $label)
                      <option value="{{ $value }}" @selected($member['role'] === $value)>{{ $label }}</option>
                    @endforeach
                  </select>
                  <x-bstorm.button type="submit" variant="secondary" size="sm">Zmień rolę</x-bstorm.button>
                </form>
                <form method="post">
                  <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
                  <input type="hidden" name="user_id" value="{{ $member['user_id'] }}">
                  <input type="hidden" name="do" value="remove">
                  <x-bstorm.button type="submit" variant="ghost" size="sm" aria-label="Usuń z projektu: {{ $member['display_name'] }}">Usuń</x-bstorm.button>
                </form>
              </span>
            @else
              <span class="rounded-full bg-bs-workspace px-2.5 py-0.5 text-sm">{{ $roleLabels[$member['role']] ?? $member['role'] }}</span>
            @endif
          </li>
        @endforeach
      </ul>
    </x-bstorm.card>

    @if ($canManage && $project['status'] === 'active')
      <x-bstorm.card title="Dodaj członka" class="self-start">
        @if ($candidates)
          <form method="post" class="flex flex-col gap-4">
            <input type="hidden" name="_bstorm_nonce" value="{{ wp_create_nonce($nonceAction) }}">
            <x-bstorm.field id="member-user" name="user_id" label="Konto" type="select" :error="$formErrors['user_id'] ?? null"
              :options="collect($candidates)->mapWithKeys(fn ($c) => [$c['id'] => $c['label'] . ($c['can_edit'] ? '' : ' — tylko odczyt')])->all()" />
            <x-bstorm.field id="member-role" name="role" label="Rola w projekcie" type="select" :options="$roleLabels" selected="viewer" :error="$formErrors['role'] ?? null" />
            <div><x-bstorm.button type="submit">Dodaj</x-bstorm.button></div>
          </form>
        @else
          <x-bstorm.state type="empty" title="Brak kont do dodania">Wszystkie konta z dostępem do Brainstormer są już członkami. Nowe konta zakłada administrator WordPress.</x-bstorm.state>
        @endif
      </x-bstorm.card>
    @endif
  </div>
@endsection
