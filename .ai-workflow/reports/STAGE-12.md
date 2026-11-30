# STAGE-12 — Szablony, personalizacja teł i eksport PDF

Status raportu: **done** (zakres lokalny).
- live: **not_verified**. AI nie jest skonfigurowane (FIXTURE), a FigJam ma blocker z etapu 07. Żaden z nich nie dotyczy etapu 12. Renderer PDF działa lokalnie i bez sieci.
- Data: 2026-11-10.

Środowisko:
- LocalWP `http://brainstormer.local/brainstormer/`, MySQL 8.4, PHP 8.5;
- git `513488a` (zmiany niezacommitowane);
- renderer i testy przeglądarkowe: chrome-headless-shell 158.0.8127.18 (Playwright 1254) z playwright-core 1.65.0, headless.

**Uwaga środowiskowa:** strona Brainstormer była zatrzymana w Local. Za zgodą operatora („dawaj dalej”) uruchomiono w tle mysqld, php-fpm i nginx tej strony z jej konfiguracji Local. Po restarcie komputera trzeba uruchomić stronę w Local.

## Wynik
Przewodnik: `.ai-workflow/PDF_EXPORT_GUIDE.md`.

- **Szablony**: 4 presety, `ux-studio` / `ux-light` oraz `marketing-studio` / `marketing-light`.
  - Kompozycja nawiązuje do Vakpol (duży tytuł okładki, numer i tytuł sekcji, stopka z numeracją) i do kierunku OhSoFresh.
  - Nie zawierają treści ani logotypów klienta.
  - Marka, stopka i numeracja są edytowalne wyłącznie jako krótki tekst.
- **Tła**:
  - dziedziczenie szablon → projekt (`project_themes`) → dokument (`content.theme`) → plansza (`page.background`), osobno dla slotów okładka/sekcja i treść;
  - rodzaje: kolor, gradient (2–4 punkty) i obraz z prywatnej biblioteki, z cover/contain, punktem ostrości i nakładką;
  - kontrast WCAG liczony w najgorszym punkcie tła, z identycznym wynikiem w PHP i JS.
- **Zmiana globalna**:
  - przed zapisem pokazuje podgląd zakresu („zmieni się N z M plansz”, oznaczone miniatury, 3 plansze przykładowe);
  - wyjątki są zachowane, a lock chroni przed konfliktem;
  - reset przywraca dziedziczenie przez usunięcie klucza.
- **Assety**:
  - PNG/JPEG/WebP w storage poza webroot;
  - podgląd tylko dla członków projektu (CSP sandbox);
  - obrazy z materiałów są przypinane do rewizji, a archiwizacja nie psuje starych rewizji.
- **Eksport PDF** (ADR-003):
  - działa ze wskazanej zapisanej rewizji, a snapshot (treść, motyw, assety z SHA) jest zamrażany przy zleceniu;
  - 1 widoczna plansza = 1 strona 960×540 pt, font Inter (woff2 `data:`);
  - overflow > 1 px blokuje eksport, z listą plansz i linkiem do edytora;
  - job `pdf_export` ma etapy ze stanem w bazie, anuluj/ponów, SHA-256, prywatne pobranie i retencję 14 dni;
  - katalogi tymczasowe są sprzątane zawsze.
- **Izolacja renderera**:
  - JS strony wyłączony, `offline`, proxy na martwy port, `MAP * ~NOTFOUND`;
  - przechwytywanie żądań przepuszcza tylko `data:`, treść przez `setContent` (bez `file://`);
  - osobny profil i TMPDIR, minimalne środowisko, limit pamięci V8 256 MB;
  - timeout 40 s i SIGKILL drzewa procesu.

## Kryteria
| ID | Status | Dowody |
|---|---|---|
| C1 | PASS | Macierz tła i dziedziczenie (integracja T1–T10); podgląd zakresu, wyjątek, lock, reset (UI D1–D4, S1–S3; HTTP H1–H8); kontrast PHP=JS (T11), alert (D2) |
| C2 | PASS | Liczba, kolejność i ukrywanie stron, starsza rewizja (E1–E4, E8); 960×540 pt, Inter, polskie znaki (E5–E10); wizualny przegląd 23 + 26 stron (`ui-reference/stage12/`, `samples/stage12/`) |
| C3 | PASS | Overflow blokuje eksport z listą (E11, UI E5–E6). Jawne kody `font_missing`, `asset_missing`, `renderer_timeout` (także zawieszony proces), `renderer_version` i `incomplete_blocks` (E12–E16b). Status `succeeded` dopiero po weryfikacji PDF |
| C4 | PASS | Prywatny storage 0440, IDOR ×6 → 404, nagłówki no-store/nosniff/CSP/SHA (HTTP E1–E16). Renderer: 0 połączeń z listenerem, http i `file://` zablokowane, JS nie wykonany, env bez sekretów (S1–S5, X1). SVG i PHP udający obraz odrzucone |
| G1 | PASS | Zmiany tylko w motywie Brainstormer. Bez commitów, pushu, deployu i aktywacji integracji. HUNTER, Guesstimate, Fill Me In, Christie i źródła referencji nietknięte |
| G2 | PASS | CSRF → 403; viewer tylko odczyt; IDOR projektów i UUID eksportów/assetów → 404; XSS escapowany, kolory walidowane |
| G3 | PASS | Migracja 0009 wykonana po backupie poza repo i po odtworzeniu na osobnej bazie testowej (checksumy 38 tabel zgodne). Bez resetów DB/Git |
| G4 | PASS | Treść traktowana jako dane: HTML budowany serwerowo z escapowaniem, CSP `default-src 'none'`. Dane testowe syntetyczne, bez treści Vakpol |
| G5 | PASS | php -l, node --check, yarn build; integracja 43/43, HTTP 36/36, UI 22/22; regresja (sekcja Testy) |
| G6 | PASS | UI 22/22: klawiatura, focus, role=status; szerokości 1440/1024/768/375 bez poziomego scrolla |
| G7 | PASS | Stany eksportu z bazy z `<progress>`, jawne błędy, „Gotowy” wyłącznie po kontroli PDF; logi bez treści |
| G8 | PASS | STAGE-12.md/.json; PDF_EXPORT_GUIDE; ADR-003, DATA_MODEL, EDITOR_GUIDE, TEST_COMMANDS, PROGRESS |
| G9 | PASS | Etap 11 jest done. Blocker live z etapu 07 nie dotyczy 12. Żadna integracja nie została aktywowana |

## Testy
| Test | Wynik |
|---|---|
| `export_integration.php` | 43/43 PASS |
| `http_export.sh` | 36/36 PASS |
| `ui_stage12.mjs` (headless) | 22/22 PASS |
| Przegląd stron PDF (`pdf_pages.mjs`) | UX 23 i marketing 26 stron przejrzane |
| Build i składnia | OK |
| Regresja etapów 01–12 (38 zestawów) | PASS. W pierwszym przebiegu 36/38. `ui_stage02` V1: viewer widział globalne „Szablony”, więc pozycję ograniczono do prawa edycji. `strategy_ux` D5: pozostałość danych testowych, na czystej bazie 41/41. Po poprawce ponownie `http_export` 36/36 i `ui_stage12` 22/22 |

## Migracje
- **0009**: tabele `assets`, `project_themes`, `exports`.
- **Backup**: `/Users/Arek/Websites/brainstormer/backups/local-20261110-1145-pre-0009.sql` (poza repo).
- **Restore**: odtworzenie na dodatkowej bazie testowej, checksumy 38 tabel zgodne.

## Naprawione w trakcie
- `SlideRenderer::money`: `strrev` uszkadzał NBSP (UTF-8), przez co wiersze budżetu w PDF i edytorze były puste. Teraz parzystość PHP↔JS sprawdza test E10c.
- Nieużywana waga fontu była traktowana jako brak fontu.
- Edytor:
  - obraz bez pliku nie otwierał uploadu (dodano szkic);
  - przestarzałe domknięcia w formularzu tła i w „Zastosuj do dokumentu”.
- Podwójny flash na stronach Szablony/Eksport; poprawiona odmiana „1 planszy”.
- Globalne menu „Szablony” widoczne tylko z prawem edycji (zgodnie z kontraktem etapu 02). Viewer ma w projekcie zakładkę tylko do odczytu.

## Ryzyka
- Ustawienia projektu nie są wersjonowane w rewizji. Do eksportu trafiają przez zamrożony snapshot, ale restore rewizji nie przywraca starego szablonu projektu.
- Luminancja obrazu jest przybliżona, więc kontrast na zróżnicowanym zdjęciu trzeba potwierdzić wzrokowo.
- Chrome pochodzi z cache Playwright użytkownika. Na serwerze trzeba zainstalować rewizję 1254 albo ustawić `BSTORM_CHROME_BIN`; w przeciwnym razie eksport kończy się jawnym błędem.
- Tabele nie są automatycznie dzielone na plansze „(cd.)”, więc eksport blokuje się do ręcznego podziału.
- Joby podejmuje też WP-Cron. Na produkcji zalecany jest systemowy cron z `wp bstorm jobs work`.
- Usługi strony uruchomiono ręcznie w tle (patrz Środowisko).

## Wznowienie
Następny etap: 13 — QA, stabilizacja i przekazanie. Checkpoint: `.ai-workflow/reports/STAGE-12.json`.
