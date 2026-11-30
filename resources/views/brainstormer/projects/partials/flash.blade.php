@if (! empty($flash))
  <x-bstorm.state type="partial" title="Gotowe" class="mb-6" live>{{ $flash }}</x-bstorm.state>
@endif

@if (! empty($formErrors['form']))
  <x-bstorm.state type="error" title="Nie zapisano zmian" class="mb-6" live>{{ $formErrors['form'] }}</x-bstorm.state>
@endif
