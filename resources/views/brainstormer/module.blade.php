@extends('brainstormer.layouts.app')

@section('title', $module['label'])

@section('content')
  <x-bstorm.page-header :title="$module['label']">
    <x-slot:meta>
      <x-bstorm.status :status="$module['status']" />
      @if ($module['stage'])
        <span class="text-sm text-bs-muted">Etap realizacji: {{ $module['stage'] }}</span>
      @endif
    </x-slot:meta>
  </x-bstorm.page-header>

  <x-bstorm.state type="unconfigured" title="Moduł jeszcze nie działa">
    {{ $module['description'] }}
    Ten ekran nie wykonuje żadnych operacji na danych — funkcja zostanie udostępniona
    @if ($module['stage']) w etapie {{ $module['stage'] }}. @else w jednym z kolejnych etapów. @endif
    <x-slot:actions>
      @if ($demoUrl)
        <x-bstorm.button variant="secondary" :href="$demoUrl">Zobacz układ na danych demonstracyjnych</x-bstorm.button>
      @endif
    </x-slot:actions>
  </x-bstorm.state>
@endsection
