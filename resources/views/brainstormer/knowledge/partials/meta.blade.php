{{-- Typ, status, evidence i ocena pewności rewizji. Pewność jest opisana jako subiektywna — nie jest dowodem. --}}
<div class="flex flex-wrap items-center gap-2 text-sm">
  <span class="inline-flex items-center rounded-full border border-bs-border-strong px-2.5 py-0.5 font-medium">{{ $catalog['types'][$rev['type']] ?? $rev['type'] }}</span>
  <x-bstorm.status :status="$rev['status']" />
  @if ($rev['evidence'] === 'sourced')
    <span class="text-bs-muted">◆ źródła: {{ $rev['ref_count'] ?? '✓' }}</span>
  @else
    <span class="inline-flex items-center gap-1 rounded-full bg-bs-warning-soft px-2.5 py-0.5 font-medium text-bs-warning">⚠ Brak evidence</span>
  @endif
  <span class="text-bs-muted">pewność (ocena): {{ $catalog['confidence'][$rev['confidence'] ?? ''] ?? 'Nie oceniono' }}</span>
</div>
