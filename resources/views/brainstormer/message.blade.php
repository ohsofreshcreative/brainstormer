@extends('brainstormer.layouts.app')

@section('title', $title)

@section('content')
  <x-bstorm.page-header :title="$title" />
  <x-bstorm.state :type="$stateType ?? 'forbidden'" :title="$title" live>
    {{ $message }}
    <x-slot:actions>
      @if ($currentUser && $navigation)
        <x-bstorm.button variant="secondary" :href="$projectsUrl">Wróć do projektów</x-bstorm.button>
      @endif
    </x-slot:actions>
  </x-bstorm.state>
@endsection
