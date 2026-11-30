# AUDIT — etap 00 (2026-11-09)

Wszystkie dane odczytane poleceniami w tej sesji; sekrety (hasła DB, klucz `key`) nie były odczytywane ani zapisywane.

## Środowisko (binding)

| Element | Wartość | Dowód |
|---|---|---|
| Katalog projektu LocalWP | `/Users/Arek/Websites/brainstormer` (`app/`, `conf/`, `logs/`) | `ls` |
| Root WordPress | `/Users/Arek/Websites/brainstormer/app/public` | `wp-config.php`, `wp-includes/version.php` |
| Motyw / root Git | `app/public/wp-content/themes/brainstormer` (jedyny motyw) | `git status`, `get_template()` = `brainstormer` |
| Git | gałąź `main`, 1 commit `513488a Initial commit` | `git log` |
| Niezacommitowane zmiany użytkownika | `package.json`, `style.css`, `vite.config.js`, `yarn.lock` (zmiana nazwy alusteel→brainstormer, podbicie Vite/Tailwind) — **pozostawione bez zmian** | `git diff` |
| URL lokalny | `http://brainstormer.local` | `wp option get siteurl` |
| Local run ID | `VDDECb6Vy` (socket `~/Library/Application Support/Local/run/VDDECb6Vy/mysql/mysqld.sock`) | `.envrc`, `ls run/` |
| Baza | MySQL 8.4.0, DB `local`, prefiks `wp_`, 12 tabel, 5 postów, 1 użytkownik | `wp eval` |
| `WP_ENVIRONMENT_TYPE` | `local` | `wp-config.php` (grep bez haseł) |
| Uploads | `app/public/wp-content/uploads` — **publiczne**, nie nadają się na pliki klientów | `wp_upload_dir()` |

## Wersje

| Narzędzie | Wersja |
|---|---|
| WordPress | 7.1.4 |
| PHP (CLI i FPM, Local lightning service) | 8.5.12; rozszerzenia gd, imagick, intl, mbstring, zip |
| WP-CLI | 2.12.0 |
| Roots Acorn | 5.0.5 (zawiera `QueueServiceProvider`, illuminate/queue + database 12.33.0) |
| ACF Composer | 3.4.4 (ACF PRO aktywny) |
| Tailwind CSS / @tailwindcss/vite | 4.3.5 |
| Vite | 8.3.7 |
| Node | 26.0.0 |
| Yarn | 1.22.22 (uwaga: `.yarnrc.yml` z `nodeLinker` sugeruje Berry — rozbieżność do wyjaśnienia przez właściciela) |
| Composer (Local) | phar Local; `composer.json` valid |

Limity web (Local `conf/`): `memory_limit 256M`, `upload_max_filesize 300M`, `post_max_size 1000M`, `max_execution_time 1200`, nginx `client_max_body_size 1000M`, **`pm.max_children = 2`** — długie zadania w requestach zablokowałyby serwer; jobs muszą działać poza requestem (ADR-001).

## Stan kodu

- Motyw to starter OhSoFresh/Sage skopiowany z projektu „AluSteel” (22 bloki ACF w `app/Blocks`, opcje `OCta/OLogos/OReviews`, hooki Woo, walkery menu). Brak jakiegokolwiek kodu aplikacji Brainstormer (Project, Discovery, Knowledge, jobs, edytor, PDF) — **status: not_existing**.
- `AGENTS.md` (=`CLAUDE.md`) opisuje inne motywy („bergermann”, 35 bloków, h2otwock w `PRZENOSINY.md`); część faktów nie zgadza się z tym repo (np. 22 a nie 35 bloków). Zasady ogólne (taby w PHP, brak `yarn build`/Acorn przez agenta, Tailwind w Blade) traktuję jako obowiązującą politykę.
- `functions.php:103` i `app/Providers/ThemeServiceProvider.php:6` odwołują się do nieistniejącej `App\Blocks\ExampleBlock` — znana niespójność, nie naprawiana w 00.
- `composer.json` wymaga `spatie/pdf-to-image` (Imagick + Ghostscript). **Ghostscript nie jest zainstalowany** (`command -v gs` puste) → rasteryzacja PDF klienta w etapie 03 wymaga decyzji (ADR-001 §Decyzje otwarte).
- W repo śledzony prywatny klucz `key` (+`key.pub`) — ryzyko bezpieczeństwa, nieodczytywany; zgłoszone właścicielowi.
- Aktywne wtyczki: ACF PRO, All-in-One WP Migration, CF7 (+DnD upload), duplicate-post, `ohsofresh-ai-content-importer-v061`, inne narzędziowe. Brak WooCommerce, Action Scheduler, Playwright w projekcie.
- Testy automatyczne: brak `tests/`, `phpunit.xml`, ESLint, skryptów `test`/`lint` w `package.json`. Dostępne: `vendor/bin/pint` (polityka: tylko na nowych plikach).
- Dokumenty `.ai-workflow/*.md` z pakietu Christie nie były obecne w repo przed etapem; etap utworzył `.ai-workflow/` z artefaktami 00 (specyfikacja pozostaje w Christie).

## Narzędzia renderowania / testów

- Playwright cache użytkownika: `chromium_headless_shell-1248` = Chrome for Testing 156.0.8078.4 (oraz chromium-1248, firefox, webkit). Brak wkhtmltopdf, weasyprint, gs, poppler.
- Figma MCP: uwierzytelniony (whoami: konto z planem OhSoFresh pro i OhSoFresh Jam starter). Nie wykonano żadnego zapisu ani odczytu boardu.

## Brak zmian obcych projektów

Pracowano wyłącznie w `/Users/Arek/Websites/brainstormer/...` i scratchpadzie sesji. Testowa baza `bstorm_restore_test` utworzona i usunięta w tym samym serwerze MySQL Brainstormer. Brak commitów, push, deployu.

## Budżet wydajności (etap 13, zmierzony — nie SLA)
**Warunki pomiaru (2026-11-10):**
- Apple M1 Pro / 32 GB, LocalWP: MySQL 8.4, PHP 8.5 FPM `pm.max_children=2`, nginx; bez cache obiektów ani opcode tuning;
- AI w trybie FIXTURE;
- renderer: Node + playwright-core 1.65.0 + chrome-headless-shell 158.

**Dataset syntetyczny TEST-S13P** (`tests/brainstormer/perf_dataset.php`):
- 10 projektów;
- 50 źródeł TXT (800 fragmentów);
- 1 sesja Discovery ze 100 pytaniami i 100 odpowiedziami;
- 2 dokumenty po 30 plansz (UX, marketing).

**Metoda:** mediana z 5 powtórzeń, liczba zapytań z `$wpdb->num_queries`. Surowe wyniki: `samples/stage13/perf-*.json`.

| Operacja | Zmierzone | Budżet (próg regresji) |
|---|---|---|
| Lista projektów / materiałów / wiedzy (zapytanie listy) | 1 zapytanie, ≤ 1 ms | ≤ 3 zapytania; listy stronicowane 24 / 100 |
| Strona HTTP (lista, przegląd, edytor) | 41–53 ms | ≤ 150 ms lokalnie |
| Sesja Discovery 100 pytań (HTTP) | 93 ms, 383 KB HTML | ≤ 250 ms; > 200 pytań blokowane limitem |
| Bootstrap edytora 30 plansz | 9 zapytań, 1,2 ms | ≤ 20 zapytań |
| Autosave dokumentu 30 plansz | 29 zapytań, mediana 5,8 ms (max 11,7) | ≤ 50 zapytań, ≤ 50 ms |
| Zapis odpowiedzi Discovery | 8 zapytań, 0,8 ms (p95 1,5) | ≤ 15 zapytań |
| Synteza 100 odpowiedzi | 210 zapytań, 26 ms, 100 propozycji | liniowo ≤ 3 zapytania/odpowiedź |
| Generacja całego dokumentu (fixture) | 46–48 zapytań, 9–15 ms | ≤ 100 zapytań (bez czasu modelu live) |
| Parsowanie TXT (job) | mediana 4,9 ms | — (PDF: limit 100 stron, timeout parsera) |
| Eksport PDF 30 plansz | 0,7–1,0 s; 91–98 KB; PHP peak 30,8 MB; renderer RSS ≤ 360 MB | ≤ 10 s / ≤ 512 MB RSS; twardy limit renderera 40 s, ≤ 80 plansz |

Indeksy list (migracja 0010): `projects(status, updated_at, id)` i `sources(project_id, status, updated_at, id)`. EXPLAIN pokazuje dla obu „Using index” zamiast filesort.
Pickery projektów w innych modułach nadal pobierają do 200 projektów bez komunikatu. Przy większej skali trzeba to zmienić (RELEASE_READINESS, ograniczenia).
