# UI_REFERENCE — design system i workspace Brainstormer (etap 02)

**Makieta obrazowa nie była dostępna.** Układ jest własną propozycją zbudowaną na podstawie tekstowego opisu w DESIGN_SYSTEM: ciemny sidebar, jasny workspace i fioletowy akcent. Nie jest odtworzeniem żadnej makiety. Wzorcem do regresji wizualnej są screenshoty w `ui-reference/`. Wszystkie pokazują dane syntetyczne.

## Assety
- Osobne wejście Vite: `resources/css/brainstormer.css` i `resources/js/brainstormer.js`. Nie są dołączane do strony WWW, a powłoka aplikacji nie ładuje `app.css` motywu.
- Tailwind 4 z `source(none)`. Skanowane są tylko `views/brainstormer`, `views/components/bstorm`, `js/brainstormer.js` i `app/Brainstormer`.
- Font: Inter 400/500/600/700, lokalny woff2 w wersjach `latin` i `latin-ext` (`resources/fonts/inter`, licencja OFL).
- Gdy w manifeście brakuje wejścia, `Assets::tags()` zwraca null. Wtedy layout pokazuje komunikat „Style aplikacji nie są zbudowane” (stan unconfigured) zamiast błędu 500.

## Tokeny (`@theme`, prefiks `bs-`)
| Token | Wartość | Użycie |
|---|---|---|
| sidebar / sidebar-hover | #171525 / #262338 | ciemny sidebar, aktywna pozycja |
| sidebar-text / sidebar-muted / sidebar-accent | #fff / #b9b3cc / #a48bf5 | tekst w sidebarze |
| workspace / surface | #f5f4f8 / #fff | jasne tło pracy i karty |
| text / muted | #211d32 / #6d687d | tekst podstawowy i pomocniczy |
| accent / accent-hover / accent-soft | #7452e8 / #5f3bd9 / #efebfd | akcent fioletowy |
| border / border-strong | #e5e1ed / #8f8a9e | border tylko dekoracyjnie; obramowania pól przez border-strong |
| focus / focus-dark | #7452e8 / #c9bdf7 | outline 3px; w sidebarze wariant dark |
| success, warning, danger, info (+ `-soft`) | #1d7044, #8a5300, #b42318, #2557a7 | statusy |

Workspace nie ma pełnego trybu ciemnego. Ciemny jest wyłącznie sidebar.

## Kontrast (WCAG, zmierzony w przeglądarce na obliczonych stylach)
| Para | Kontrast |
|---|---|
| tekst / workspace | 14.91 |
| muted / surface | 5.35 |
| muted / workspace | 4.88 |
| biały na accent (przycisk główny) | 5.10 |
| błąd pola (danger) | 6.57 |
| link w sidebarze (sidebar-muted) | 8.87 |
| aktywny link w sidebarze | 15.22 |
| statusy (done / stale / failed / pending / running / demo) | 4.88–6.05 |
| focus-dark na sidebarze | 10.34 (non-text ≥ 3) |

## Komponenty (`resources/views/components/bstorm/`)
- `button`: warianty primary, secondary, ghost, danger; rozmiary sm i md (min. 44 px w md). Z parametrem `unavailable="…"` przycisk ma `aria-disabled` i pokazuje pod sobą wyjaśnienie powiązane przez `aria-describedby`. Tak są oznaczane wszystkie niegotowe akcje.
- `status`: zawsze ikona i etykieta, kolor jest tylko dodatkowym sygnałem. Statusy: done, available, running, partial, pending, planned, stale, blocked, failed, interrupted, invalid, demo.
- `state`: loading, empty, error, partial, stale, unconfigured, forbidden. Opcjonalnie `role` w trybie live i slot `actions`.
- `field`: text, textarea i select z labelem, `hint`, `error` (`aria-invalid`, `aria-describedby`) oraz stylem `disabled`.
- `tabs`: tablist ARIA, panele w nazwanych slotach; klawisze ←/→/Home/End.
- `drawer`: modalny panel z pułapką fokusu, zamykany Esc. Po zamknięciu fokus wraca do przycisku otwierającego. Wariant `breakpoint="xl"` od 1280 px staje się zwykłą kolumną.
- `card`, `page-header` (sloty `meta` i `actions`), `thumbnail` (16:9 z numerem i tytułem), `demo-notice`.
- Partiale: `inspector` (zakładki Treść / Układ / Tło, pola nieaktywne) oraz `strategy-outline` (wspólny szkielet UX i Marketing).

## Powłoka i nawigacja
- Sidebar: stały od 1024 px. Poniżej 1024 px działa jako drawer otwierany przyciskiem „Menu”.
- Sidebar zawiera blok kontekstu projektu, nawigację zależną od roli i blok użytkownika z rolą i linkiem „Wyloguj”.
- Nawigacja: Projekty, Discovery, Wiedza, UX Strategy, Marketing Strategy, Szablony (`edit_project`), Ustawienia (`manage_projects`), Postęp, Widoki wzorcowe.
- Pozycje bez uprawnień nie są pokazywane. Wejście bezpośrednie kończy się 403 ze stanem forbidden.
- Moduły niegotowe mają etykietę „wkrótce” i ekran z numerem etapu, w którym powstaną, oraz linkiem do układu demo. Żaden z nich nie udaje działającej funkcji.
- Na każdej stronie jest link „Przejdź do treści” i `main#bstorm-main`. Domyślna strona po logowaniu to `/brainstormer/projekty`.

## Widoki wzorcowe (`/brainstormer/wzorce/…`, dane demonstracyjne)
| Ścieżka | Zawartość |
|---|---|
| `wzorce` | indeks |
| `wzorce/komponenty` | biblioteka komponentów |
| `wzorce/stany` | długi tytuł projektu oraz stany loading, empty, error, partial, stale, unconfigured i brak uprawnień |
| `wzorce/discovery` | układ Discovery: pytania, warsztat, podsumowanie |
| `wzorce/ux`, `wzorce/marketing` | osobne układy raportów strategii |
| `wzorce/edytor` | szkielet edytora: miniatury, plansza 16:9, inspektor; poniżej 1280 px panele boczne jako drawery |

## Responsywność i dostępność
- Sprawdzone szerokości: 1440, 1280, 768 i 390 px. Na żadnej nie ma poziomego scrolla całego UI.
- Przy tekście powiększonym do 200% (1280 i 390 px) też nie ma poziomego scrolla.
- Przy `prefers-reduced-motion` animacje i przejścia są wyłączone.
- Długie tytuły łamią się dzięki `break-words` i `min-w-0`.

## Screenshoty referencyjne (`ui-reference/`)
- `<trasa>-<szerokość>.png` dla tras projekty, postep, discovery (placeholder), wzorce, wzorce-komponenty, wzorce-stany, wzorce-discovery, wzorce-ux, wzorce-marketing i wzorce-edytor, każda w szerokościach 1440, 1280, 768 i 390.
- Stany dodatkowe: `menu-open-390.png`, `editor-inspector-drawer-768.png`, `text-zoom-200-1280.png`, `postep-api-error-1280.png`, `viewer-forbidden-1280.png`.
- `ui_stage02-results.json` zawiera wyniki 84 kontroli.
- Uwaga: na zrzutach fullPage sidebar kończy się na wysokości okna. To efekt połączenia `sticky` z `h-screen` przy zrzucie, a nie błąd układu.
- Regeneracja: `TEST_COMMANDS.md` → „UI etapu 02”.
