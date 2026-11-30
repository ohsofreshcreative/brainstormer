@props(['id', 'label', 'type' => 'text', 'hint' => null, 'error' => null, 'options' => [], 'selected' => null])

@php
  $describedBy = trim(($hint ? $id . '-hint ' : '') . ($error ? $id . '-error' : ''));
  $control = 'w-full min-h-11 rounded-lg border bg-bs-surface px-3 py-2 text-bs-text disabled:cursor-not-allowed disabled:bg-bs-workspace disabled:text-bs-muted '
    . ($error ? 'border-bs-danger' : 'border-bs-border-strong');
@endphp

<div class="flex min-w-0 flex-col gap-1.5">
  <label for="{{ $id }}" class="font-medium">{{ $label }}</label>

  @if ($type === 'textarea')
    <textarea id="{{ $id }}" @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif @if ($error) aria-invalid="true" @endif {{ $attributes->merge(['class' => $control, 'rows' => 4]) }}>{{ $slot }}</textarea>
  @elseif ($type === 'select')
    <select id="{{ $id }}" @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif {{ $attributes->merge(['class' => $control]) }}>
      @foreach ($options as $value => $text)
        <option value="{{ $value }}" @selected((string) $selected === (string) $value)>{{ $text }}</option>
      @endforeach
    </select>
  @else
    <input id="{{ $id }}" type="{{ $type }}" @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif @if ($error) aria-invalid="true" @endif {{ $attributes->merge(['class' => $control]) }}>
  @endif

  @if ($hint)
    <p id="{{ $id }}-hint" class="text-sm text-bs-muted">{{ $hint }}</p>
  @endif

  @if ($error)
    <p id="{{ $id }}-error" class="text-sm text-bs-danger"><span aria-hidden="true">✕ </span>{{ $error }}</p>
  @endif
</div>
