{{-- Porównanie dwóch wersji wpisu: pola, tytuł, treść, uwagi i źródła. $diff z KnowledgeController::revisionDiff, $labelA / $labelB — nazwy stron. --}}
<div class="flex flex-col gap-5">
  <div class="overflow-x-auto">
    <table class="w-full min-w-[30rem] text-left text-sm">
      <caption class="sr-only">Porównanie pól</caption>
      <thead class="border-b border-bs-border text-bs-muted">
        <tr><th scope="col" class="py-2 pr-3">Pole</th><th scope="col" class="py-2 pr-3">{{ $labelA }}</th><th scope="col" class="py-2">{{ $labelB }}</th></tr>
      </thead>
      <tbody>
        @foreach ($diff['fields'] as $field)
          <tr class="border-b border-bs-border">
            <th scope="row" class="py-2 pr-3 font-medium">{{ $field['label'] }}@if ($field['changed']) <span class="text-bs-warning">● zmiana</span>@endif</th>
            <td class="py-2 pr-3">{{ $field['a'] }}</td>
            <td class="py-2">{{ $field['b'] }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>

  <div><h3 class="mb-2 font-semibold">Tytuł</h3>@include('brainstormer.knowledge.partials.diff', ['ops' => $diff['title'], 'label' => 'Tytuł'])</div>
  <div><h3 class="mb-2 font-semibold">Treść</h3>@include('brainstormer.knowledge.partials.diff', ['ops' => $diff['body'], 'label' => 'Treść'])</div>
  <div><h3 class="mb-2 font-semibold">Uwagi o evidence</h3>@include('brainstormer.knowledge.partials.diff', ['ops' => $diff['evidence_note'], 'label' => 'Uwagi o evidence'])</div>

  <div>
    <h3 class="mb-2 font-semibold">Źródła</h3>
    @if (! $diff['refsAdded'] && ! $diff['refsRemoved'])
      <p class="text-sm text-bs-muted">Źródła: bez zmian ({{ count($diff['refsKept']) }}).</p>
    @endif
    <ul class="flex flex-col gap-1 text-sm">
      @foreach ($diff['refsAdded'] as $label)
        <li class="break-words rounded bg-bs-success-soft px-2 py-1"><span aria-hidden="true">+ </span><span class="sr-only">Dodano źródło:</span>{{ $label }}</li>
      @endforeach
      @foreach ($diff['refsRemoved'] as $label)
        <li class="break-words rounded bg-bs-danger-soft px-2 py-1"><span aria-hidden="true">− </span><span class="sr-only">Usunięto źródło:</span>{{ $label }}</li>
      @endforeach
      @if ($diff['refsAdded'] || $diff['refsRemoved'])
        @foreach ($diff['refsKept'] as $label)
          <li class="break-words px-2 py-1 text-bs-muted">{{ $label }}</li>
        @endforeach
      @endif
    </ul>
  </div>
</div>
