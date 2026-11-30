@extends('brainstormer.layouts.app')

@section('title', 'Układ UX Strategy')

@section('content')
  @include('brainstormer.partials.strategy-outline', [
    'title' => 'UX Strategy',
    'stage' => '09',
    'sections' => \App\Brainstormer\Support\DemoData::uxSections(),
  ])
@endsection
