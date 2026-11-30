@extends('brainstormer.layouts.app')

@section('title', 'Logowanie')

@section('content')
  <div class="mx-auto mt-8 w-full max-w-md">
    <p class="mb-2 text-lg font-bold">Brainstormer</p>
    <x-bstorm.card>
      <h1 class="mb-4 text-2xl font-bold">Logowanie</h1>

      @if ($loggedInWithoutAccess)
        <x-bstorm.state type="forbidden" title="Brak dostępu do Brainstormer" live>
          To konto nie ma roli Brainstormer.
          <x-slot:actions>
            <x-bstorm.button variant="secondary" :href="$logoutUrl" data-bs-logout>Wyloguj się</x-bstorm.button>
          </x-slot:actions>
        </x-bstorm.state>
      @else
        <p class="mb-4 text-bs-muted">Zaloguj się kontem WordPress z rolą Brainstormer.</p>

        <div class="bstorm-login [&_label]:mb-1.5 [&_label]:block [&_label]:font-medium [&_p]:mb-4 [&_.input]:min-h-11 [&_.input]:w-full [&_.input]:rounded-lg [&_.input]:border [&_.input]:border-bs-border-strong [&_.input]:px-3 [&_.login-remember_label]:inline-flex [&_.login-remember_label]:items-center [&_.login-remember_label]:gap-2 [&_.button-primary]:min-h-11 [&_.button-primary]:cursor-pointer [&_.button-primary]:rounded-lg [&_.button-primary]:bg-bs-accent [&_.button-primary]:px-5 [&_.button-primary]:font-medium [&_.button-primary]:text-white">
          {!! wp_login_form([
            'echo' => false,
            'redirect' => $redirectTo,
            'form_id' => 'bstorm-login',
            'label_username' => 'Login lub e-mail',
            'label_password' => 'Hasło',
            'label_remember' => 'Zapamiętaj mnie',
            'label_log_in' => 'Zaloguj',
            'remember' => true,
          ]) !!}
        </div>
      @endif
    </x-bstorm.card>
  </div>
@endsection
