@props(['number', 'title', 'type' => 'content', 'current' => false, 'href' => null])

{{--
  Miniatura planszy 16:9: numer, tytuł, typ. Z `href` — link fokusowalny (edytor, etap 11);
  bez `href` — element nieinteraktywny (szkielet), żeby nie tworzyć martwych linków.
--}}
@php
  $tag = $href ? 'a' : 'div';
  $classes = 'block min-w-0 rounded-lg border-2 p-2 ' . ($current ? 'border-bs-accent' : 'border-transparent') . ($href ? ' hover:border-bs-border-strong' : '');
@endphp

<{{ $tag }} @if ($href) href="{{ $href }}" @endif @if ($current) aria-current="true" @endif {{ $attributes->merge(['class' => $classes]) }}>
  <span class="flex aspect-video items-center justify-center rounded-md border border-bs-border text-sm {{ $type === 'cover' ? 'bg-bs-sidebar text-white' : ($type === 'section' ? 'bg-bs-accent-soft text-bs-text' : 'bg-bs-surface text-bs-muted') }}">
    {{ $type === 'cover' ? 'Okładka' : ($type === 'section' ? 'Sekcja' : 'Treść') }}
  </span>
  <span class="mt-1.5 flex gap-2 text-sm">
    <span class="font-semibold">{{ $number }}</span>
    <span class="min-w-0 break-words">{{ $title }}</span>
    @if ($current)<span class="sr-only">(wybrana)</span>@endif
  </span>
</{{ $tag }}>
