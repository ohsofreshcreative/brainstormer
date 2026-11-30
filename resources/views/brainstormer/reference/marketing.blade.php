@extends('brainstormer.layouts.app')

@section('title', 'Układ Marketing Strategy')

@section('content')
  @include('brainstormer.partials.strategy-outline', [
    'title' => 'Marketing Strategy',
    'stage' => '10',
    'sections' => \App\Brainstormer\Support\DemoData::marketingSections(),
  ])
@endsection
