<!doctype html>
<html lang="pl" data-theme="{{ $uiPrefs['theme'] ?? 'light' }}" data-accent="{{ $uiPrefs['accent'] ?? 'violet' }}" data-scale="{{ $uiPrefs['scale'] ?? '100' }}">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  @if ($currentUser)
    <meta name="bstorm-rest-nonce" content="{{ wp_create_nonce('wp_rest') }}">
  @endif
  <title>@yield('title') · Brainstormer</title>
  {{-- Ikona witryny z Ustawienia → Ogólne (WordPress); bez ustawionej ikony nic nie jest wypisywane --}}
  @php wp_site_icon() @endphp
  {!! $assets !!}
</head>

<body class="bstorm-app min-h-screen">
  <a href="#bstorm-main" class="bstorm-skip sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-bs-surface focus:px-4 focus:py-2">
    Przejdź do treści
  </a>

  @if (! $assets)
    <div role="alert" data-state="unconfigured" class="border-b border-bs-border-strong bg-bs-workspace px-4 py-3">
      <strong>Style aplikacji nie są zbudowane.</strong>
      Brak wpisu <code>resources/css/brainstormer.css</code> w manifeście Vite — operator uruchamia <code>yarn build</code>. Widok działa bez stylów.
    </div>
  @endif

  <div class="flex min-h-screen">
    @if ($navigation)
      <div id="bs-sidebar" data-open="false"
        class="max-lg:fixed max-lg:inset-0 max-lg:z-40 max-lg:invisible max-lg:data-[open=true]:visible lg:sticky lg:top-0 lg:h-screen lg:w-64 lg:shrink-0">
        <button type="button" data-bs-drawer-close tabindex="-1" aria-label="Zamknij menu" class="absolute inset-0 bg-bs-sidebar/60 lg:hidden"></button>

        <aside class="bs-sidebar relative flex h-full w-64 max-w-[85vw] flex-col overflow-y-auto overflow-x-hidden text-bs-sidebar-text">
          <div class="flex items-start justify-between gap-3 px-6 pb-6 pt-6">
            <a href="{{ $projectsUrl }}" class="flex min-w-0 items-center gap-3">
              <svg width="34" height="34" viewBox="0 0 34 34" aria-hidden="true" focusable="false" class="shrink-0">
                <defs><linearGradient id="bs-logo-g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ff4fd8"/><stop offset="1" stop-color="#8b3dff"/></linearGradient></defs>
                <g stroke="url(#bs-logo-g)" stroke-width="4.5" stroke-linecap="round"><path d="M17 3v28M3 17h28M7.1 7.1l19.8 19.8M26.9 7.1 7.1 26.9"/></g>
              </svg>
              <span class="min-w-0">
                <span class="block text-[1.375rem] font-bold leading-tight tracking-tight">Brainstormer<sup class="text-[0.625rem] font-normal">®</sup></span>
                <span class="block text-[0.8125rem] text-bs-sidebar-muted">Creative Strategy Studio</span>
              </span>
            </a>
            <button type="button" data-bs-drawer-close class="min-h-11 rounded-lg px-2 text-bs-sidebar-muted hover:bg-bs-sidebar-hover lg:hidden">Zamknij</button>
          </div>

          @if ($projectSwitcher)
            <details class="group relative mx-3 mb-5" data-bs-menu data-project-context>
              <summary class="flex min-h-14 cursor-pointer list-none items-center gap-3 rounded-bs-control border border-white/10 bg-white/5 px-4 hover:bg-bs-sidebar-hover [&::-webkit-details-marker]:hidden">
                <span class="min-w-0 flex-1">
                  <span class="block text-xs text-bs-sidebar-muted">Projekt</span>
                  <span class="block truncate font-medium">{{ $projectSwitcher['current']['name'] ?? 'Wybierz projekt' }}</span>
                </span>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" class="shrink-0 transition group-open:rotate-180"><path d="M6 9l6 6 6-6"/></svg>
              </summary>
              <div class="absolute inset-x-0 z-30 mt-2 rounded-bs-control border border-white/10 bg-[#1c1838] p-1 shadow-2xl">
                @if ($projectSwitcher['items'])
                  <ul class="max-h-72 overflow-y-auto">
                    @foreach ($projectSwitcher['items'] as $p)
                      @php $isCurrent = ($projectSwitcher['current']['uuid'] ?? null) === $p['uuid']; @endphp
                      <li>
                        <a href="{{ $p['link'] }}" @if ($isCurrent) aria-current="true" @endif
                          class="flex min-h-11 items-center gap-2 rounded-lg px-3 text-bs-sidebar-muted hover:bg-bs-sidebar-hover hover:text-white aria-[current=true]:text-white">
                          <span class="min-w-0 flex-1 truncate">{{ $p['name'] }}</span>
                          @if ($isCurrent)<x-bstorm.icon name="check" size="16" /><span class="sr-only">(wybrany)</span>@endif
                        </a>
                      </li>
                    @endforeach
                  </ul>
                @else
                  <p class="px-3 py-2 text-sm text-bs-sidebar-muted">Nie masz jeszcze projektów.</p>
                @endif
                <div class="mt-1 border-t border-white/10 pt-1">
                  <a href="{{ $projectSwitcher['allUrl'] }}" class="flex min-h-11 items-center rounded-lg px-3 text-bs-sidebar-muted hover:bg-bs-sidebar-hover hover:text-white">Wszystkie projekty</a>
                  @if ($projectSwitcher['newUrl'])
                    <a href="{{ $projectSwitcher['newUrl'] }}" class="flex min-h-11 items-center gap-2 rounded-lg px-3 text-bs-sidebar-muted hover:bg-bs-sidebar-hover hover:text-white"><x-bstorm.icon name="plus" size="16" />Nowy projekt</a>
                  @endif
                </div>
              </div>
            </details>
          @endif

          <nav aria-label="Główna nawigacja" class="px-3">
            <ul class="flex flex-col gap-1">
              @foreach ($navigation as $item)
                <li>
                  <a href="{{ $item['url'] }}" @if ($item['active']) aria-current="page" @endif
                    class="flex min-h-12 items-center gap-3 rounded-bs-control px-4 text-bs-sidebar-muted hover:bg-bs-sidebar-hover hover:text-white aria-[current=page]:bg-bs-sidebar-hover aria-[current=page]:text-white aria-[current=page]:font-medium">
                    <x-bstorm.icon :name="$item['icon']" />
                    <span class="min-w-0 flex-1">{{ $item['label'] }}</span>
                    @if ($item['status'] === 'planned')
                      <span class="text-xs">wkrótce<span class="sr-only"> — moduł w przygotowaniu</span></span>
                    @endif
                  </a>
                </li>
              @endforeach
            </ul>
          </nav>

          <div class="mt-6 flex items-center gap-3 px-6 text-sm">
            <span class="min-w-0 flex-1">
              <span class="block truncate font-medium">{{ $currentUser->display_name }}</span>
              <span class="block text-xs text-bs-sidebar-muted">{{ $roleLabel }}</span>
            </span>
            <a href="{{ $logoutUrl }}" data-bs-logout class="inline-flex min-h-11 items-center gap-1 rounded-lg px-2 text-bs-sidebar-muted hover:bg-bs-sidebar-hover hover:text-white">
              <x-bstorm.icon name="logout" size="18" /><span>Wyloguj</span>
            </a>
          </div>

          <div class="bs-character mt-auto w-full shrink-0" aria-hidden="true"></div>
        </aside>
      </div>
    @endif

    <div class="flex min-w-0 flex-1 flex-col">
      @if ($navigation)
        <div class="sticky top-0 z-30 flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-bs-border bg-bs-surface px-4 py-2 lg:hidden">
          <button type="button" data-bs-drawer-open aria-controls="bs-sidebar" aria-expanded="false"
            class="inline-flex min-h-11 items-center gap-2 rounded-bs-control border border-bs-border px-3 font-medium"><x-bstorm.icon name="menu" />Menu</button>
          <span class="min-w-0 break-words font-bold">Brainstormer</span>
        </div>
      @endif

      <main id="bstorm-main" tabindex="-1" class="min-w-0 flex-1 px-4 py-6 md:px-10 md:py-6">
        @yield('content')
      </main>
    </div>
  </div>
</body>

</html>
