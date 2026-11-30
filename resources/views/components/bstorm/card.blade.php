@props(['title' => null, 'level' => 'h2'])

<section {{ $attributes->merge(['class' => 'min-w-0 bs-glass rounded-bs-card p-5']) }}>
  @if ($title)
    <{{ $level }} class="mb-3 break-words text-lg font-semibold">{{ $title }}</{{ $level }}>
  @endif
  {{ $slot }}
</section>
