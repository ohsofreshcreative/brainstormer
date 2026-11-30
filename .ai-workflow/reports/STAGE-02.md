# STAGE-02 — Design system i workspace

- Status: **done** (zakres: lokalnie)
- Integracje live: AI nieskonfigurowane, FigJam niezweryfikowany, API Christie niedostępne
- Data: 2026-11-09 · commit bazowy `513488a`, zmiany niezacommitowane · deploy: nie

## Wynik
Powłoka aplikacji `/brainstormer/` ma własne wejście Vite (`brainstormer.css` i `brainstormer.js`). Używa Tailwinda 4 i lokalnego fontu Inter.

Układ to ciemny sidebar, jasny workspace i fioletowy akcent. Nawigacja zależy od roli:
- moduły niegotowe są oznaczone „wkrótce”,
- ekran modułu pokazuje numer etapu, w którym moduł powstanie,
- pozycje bez uprawnień są ukryte, a wejście bezpośrednie kończy się 403.

Biblioteka komponentów `x-bstorm.*` i widoki wzorcowe na danych demonstracyjnych są opisane w `UI_REFERENCE.md`.

**Makieta obrazowa nie była dostępna.** Wzorcem do regresji są screenshoty w `ui-reference/` (45 plików).

## Zmiany
- `vite.config.js`: dodane dwa wejścia. Zmiany użytkownika w tym pliku zostały zachowane.
- `resources/css/brainstormer.css`, `resources/js/brainstormer.js`, `resources/fonts/inter/**`.
- `resources/views/components/bstorm/*`: 11 komponentów.
- `resources/views/brainstormer/**`: layout, logowanie, komunikaty, Postęp, Projekty, ekran modułu, partiale, 7 widoków wzorcowych.
- `app/Brainstormer/`:
  - `Support/Assets`, `Support/Navigation`, `Support/DemoData`, `Projects/ProjectRepository`;
  - Router: trasy modułów, widoków wzorcowych i Projektów; po logowaniu przekierowanie na `/projekty`.
- `tests/brainstormer/ui_stage02.mjs` (nowy); w `ui_check.mjs` krok U4 prowadzi teraz do `/projekty`.
- `public/build/**`: wynik `yarn build`, uruchomionego przez agenta za zgodą użytkownika.

## Testy
| Test | Wynik |
|---|---|
| `php -l`, `node --check` | PASS |
| Render 32 tras (operator i viewer, przed buildem) | PASS |
| `yarn build` | PASS |
| UI etapu 02, przebieg 1 | FAIL 80/84 (zoom 200%) |
| UI etapu 02 po poprawkach | **PASS 84/84** |
| `ui_check` (regresja 01) | PASS 12/12 |
| Integracyjne (regresja 01) | PASS 26/26 |
| Smoke HTTP (regresja 01) | PASS 23/23 |

Zakres UI etapu 02:
- 10 widoków w szerokościach 1440, 1280, 768 i 390 px bez poziomego scrolla;
- tekst powiększony do 200%;
- klawiatura: link „Przejdź do treści”, kolejność Tab, zakładki, drawer (pułapka fokusu, Esc, powrót fokusu), menu mobilne;
- kontrast 12 par, od 4.88 do 15.22;
- reduced motion, błąd API (aria-live), role.

## Usterki wykryte w testach
1. Przy tekście 200% i szerokości 390 px mobilny pasek górny wychodził poza ekran. Teraz się zawija.
2. W edytorze przy 1280 px stałe kolumny siatki w `rem` powodowały przepełnienie. Zastąpione `minmax(0, …)`.
3. Poprawki z przeglądu screenshotów:
   - pola `disabled` dostały wyróżniony styl;
   - siatka miniatur w bibliotece komponentów ma 2 kolumny, żeby tytuły nie łamały się w środku słowa.

## Kryteria
C1–C3: PASS. G1–G9: PASS. Dowody są w pliku JSON.

## Ryzyka
- UI jest interpretacją opisu, bo makiety nie było.
- `public/build` (łącznie z hashami assetów strony WWW) trzeba commitować po stronie użytkownika.
- Zoom testowano przez `font-size` na `html`, a nie przez prawdziwy zoom przeglądarki.
- Binarka Chromium w cache Playwright jest niestabilna.

## Wznowienie
Etap 03: projekty i materiały klienta. Aktywować „Nowy projekt”, członkostwa i upload na komponentach `x-bstorm`.
