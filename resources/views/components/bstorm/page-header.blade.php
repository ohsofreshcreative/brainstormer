@props(['title', 'eyebrow' => null])

<header {{ $attributes->merge(['class' => 'mb-6 flex flex-wrap items-start justify-between gap-4']) }}>
  <div class="min-w-0">
    @if ($eyebrow)
      <p class="text-sm font-medium text-bs-muted">{{ $eyebrow }}</p>
    @endif
    <h1 class="break-words text-2xl font-bold md:text-3xl">{{ $title }}</h1>
    @isset($meta)
      <div class="mt-2 flex flex-wrap items-center gap-2">{{ $meta }}</div>
    @endisset
  </div>
  @isset($actions)
    <div class="flex flex-wrap items-start gap-3">{{ $actions }}</div>
  @endisset
</header>
