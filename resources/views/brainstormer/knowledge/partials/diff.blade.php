{{-- Diff liniowy: zmiana oznaczona znakiem i tekstem (nie tylko kolorem). $ops z TextDiff::lines, $label — nazwa pola. --}}
@if (\App\Brainstormer\Support\TextDiff::changed($ops))
  <ol class="overflow-x-auto rounded-lg border border-bs-border font-mono text-sm" aria-label="{{ $label }} — zmiany">
    @foreach ($ops as $op)
      <li @class([
        'flex gap-2 px-3 py-0.5 whitespace-pre-wrap break-words',
        'bg-bs-success-soft text-bs-success' => $op['op'] === 'add',
        'bg-bs-danger-soft text-bs-danger' => $op['op'] === 'del',
      ])>
        <span aria-hidden="true" class="shrink-0">{{ ['add' => '+', 'del' => '−', 'same' => ' '][$op['op']] }}</span>
        @if ($op['op'] !== 'same')<span class="sr-only">{{ $op['op'] === 'add' ? 'Dodano:' : 'Usunięto:' }}</span>@endif
        <span class="min-w-0 text-bs-text">{{ $op['text'] === '' ? ' ' : $op['text'] }}</span>
      </li>
    @endforeach
  </ol>
@else
  <p class="text-sm text-bs-muted">{{ $label }}: bez zmian.</p>
@endif
