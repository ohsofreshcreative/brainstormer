# TEST_COMMANDS

Uruchamiaj z katalogu motywu `app/public/wp-content/themes/brainstormer`, po `source ../../../../.envrc` (PATH do PHP 8.5.12, MySQL 8.4, WP-CLI z Local).

## Zmienne pomocnicze

```bash
source /Users/Arek/Websites/brainstormer/app/.envrc
SOCK="$HOME/Library/Application Support/Local/run/VDDECb6Vy/mysql/mysqld.sock"
WP() { php -d "mysqli.default_socket=$SOCK" "$(which wp)" --path=/Users/Arek/Websites/brainstormer/app/public "$@"; }
CHROME="$(ls -d ~/Library/Caches/ms-playwright/chromium_headless_shell-1248/*/chrome-headless-shell)"  # do przypięcia w 12
```

## Baseline (agent)

| Cel | Komenda | Oczekiwany wynik |
|---|---|---|
| Lint PHP | `for f in $(find app config functions.php index.php -name '*.php'); do php -l "$f" >/dev/null || echo FAIL $f; done` | brak `FAIL` |
| Composer | `composer validate --no-check-publish` | `valid` |
| Składnia JS | `node --check vite.config.js && for f in resources/js/*.js resources/js/blocks/*.js; do node --check "$f"; done` | exit 0 |
| Środowisko | `WP option get siteurl; WP eval 'global $wpdb; echo $wpdb->db_server_info();'` | `http://brainstormer.local`, `8.4.0` |
| Próba PDF | `<venv>/bin/python -I .ai-workflow/prototypes/pdf/render_trial.py "$CHROME" <fonts_dir> <out_dir>` + `verify_pdf.py <out>/trial-split.pdf` | unsplit zablokowany, split: 6 stron 960×540 pt, tylko Inter, 0 brakujących znaków |
| Kontrakt FigJam | `<venv>/bin/python -I .ai-workflow/prototypes/figjam/roundtrip_trial.py .ai-workflow/prototypes/figjam/discovery-exchange.schema.json` | exit 0, 13×PASS |

`<venv>`: venv poza repo z `pypdf==5.1.0 jsonschema==4.23.0`; `<fonts_dir>`: Inter woff2 (`@fontsource/inter@5.0.18`, subsety latin/latin-ext, 400/700).

## Komendy uruchamiane przez użytkownika (polityka AGENTS.md)

| Cel | Komenda |
|---|---|
| Build produkcyjny | `yarn build` (wynik w `public/build`, śledzony w Git) |
| Cache ACF | `wp acorn acf:cache` |
| Cache widoków | `wp acorn view:clear` |

## Aplikacja (od etapu 01)

| Cel | Komenda | Oczekiwany wynik |
|---|---|---|
| Backup przed migracją | `mysqldump --socket="$SOCK" -uroot -p… --single-transaction --routines --triggers local > /Users/Arek/Websites/brainstormer/backups/local-<ts>.sql` | exit 0 (poświadczenia domyślne Local, nie zapisywać w repo) |
| Restore testowy | `mysql … -e "CREATE DATABASE bstorm_restore_test"; mysql … bstorm_restore_test < dump; CHECKSUM TABLE …; DROP DATABASE bstorm_restore_test` | sumy zgodne |
| Migracje | `WP bstorm migrate` (2× — drugie = „Zastosowane: brak”) ; `WP bstorm migrate-status` | exit 0 |
| Konta testowe | `WP bstorm test-accounts` | hasła tylko w `app/bstorm-private/test-accounts.json` |
| Import postępu (operator) | `WP bstorm progress import --user=bstorm_test_operator` ; `WP bstorm progress show` | import tylko z capability `bstorm_manage_progress` |
| Testy integracyjne | `php tests/brainstormer/make_fixtures.php <scratch>/reports && WP eval-file tests/brainstormer/integration.php <scratch>/reports` | `Success: 26 testów PASS` |
| Smoke HTTP | `bash tests/brainstormer/http_smoke.sh /Users/Arek/Websites/brainstormer/app/bstorm-private/test-accounts.json <scratch>/http` | `SUMMARY … fail=0` |
| UI headless (bez screenshotów) | `node tests/brainstormer/ui_check.mjs <dir z playwright-core> <chrome-headless-shell> <plik kont>` | exit 0, 12×PASS (od 02: logowanie → /projekty) |
| UI etapu 02 (screenshoty, klawiatura, zoom, kontrast, role) | `yarn build`, potem `node tests/brainstormer/ui_stage02.mjs <dir z playwright-core> <chrome-headless-shell> <plik kont> <katalog screenshotów>` | exit 0, 84×PASS; screenshoty → `.ai-workflow/ui-reference/` |

| Fixture etapu 03 (syntetyczne) | `php tests/brainstormer/make_source_fixtures.php <scratch>/srcfix` | 17 plików (PDF valid/scan/mixed/canvas 20000×12000 pt/105 stron/corrupt, spoofy, HTML/SVG, huge.png, big.txt 26 MiB) |
| Integracja etapu 03 (projekty, członkostwo, notatki, walidacja uploadu, parser, joby, IDOR, usuwanie) | `WP eval-file tests/brainstormer/sources_integration.php <scratch>/srcfix` (`keep` = bez sprzątania) | `Success: 55 testów PASS` |
| HTTP etapu 03 (multipart, CSRF, IDOR, cofnięcie członkostwa, pobieranie, worker, timeout, ponowienie) | `bash tests/brainstormer/http_sources.sh <plik kont> <scratch>/srcfix <scratch>/hs <wrapper WP-CLI>` | `SUMMARY pass=38 fail=0` |
| UI etapu 03 (klawiatura, stany, 4 szerokości, zoom 200%, kontrast, viewer 403/404) | `node tests/brainstormer/ui_stage03.mjs <playwright-core> <chrome-headless-shell> <plik kont> <scratch>/srcfix <katalog screenshotów> <wrapper WP-CLI>` | exit 0, 54×PASS |
| Realny odczyt PDF (smalot, izolowany worker) | `WP eval-file tests/brainstormer/pdf_real.php <scratch>/srcfix <wrapper WP-CLI>` | `Success: 13 testów PASS` |
| Integracja etapu 04 (wiedza: rewizje, refs spoza projektu, konflikt dwóch sesji + 3 procesy równolegle, snapshot po edycji, stale UX/marketing, konflikty źródeł, role) | `WP eval-file tests/brainstormer/knowledge_integration.php <scratch>/srcfix` | `Success: 45 testów PASS` |
| HTTP etapu 04 (formularze z nonce, dwa logowania → odłożony zapis, snapshot, konflikt źródeł, IDOR, viewer) | `bash tests/brainstormer/http_knowledge.sh <plik kont> <scratch>/srcfix <scratch>/hk <wrapper WP-CLI>` | `SUMMARY pass=34 fail=0` |
| UI etapu 04 (klawiatura, stany, 11 widoków × 4 szerokości, zoom 200%, kontrast, viewer) | `yarn build`, potem `node tests/brainstormer/ui_stage04.mjs <playwright-core> <chrome-headless-shell> <plik kont> <scratch>/srcfix <katalog screenshotów> <wrapper WP-CLI>` | exit 0, 78×PASS |
| Integracja etapu 05 (konfiguracja/unconfigured, kontekst i limity, idempotencja, fixture: zły JSON, brak źródeł, cudzy source_id, injection, za duży kontekst/odpowiedź; timeout, 429, 5xx, 401, budżet, anulowanie, restart po checkpoincie, HTTP mock obu formatów, brak sekretów w bazie, konflikt base_revision, role) | `WP eval-file tests/brainstormer/ai_integration.php <scratch>/srcfix` (`keep` = bez sprzątania) | `Success: 54 testów PASS` |
| HTTP etapu 05 (zgoda materiału na AI, nonce, ten sam request_token → jeden przebieg/job, worker, akceptacja z poprawką, konflikt 409, anulowanie/ponowienie, viewer, IDOR) | `bash tests/brainstormer/http_ai.sh <plik kont> <scratch>/srcfix <scratch>/ha <wrapper WP-CLI>` | `SUMMARY pass=32 fail=0` |
| UI etapu 05 (stany fixture/unconfigured/off, klawiatura, loading/error/cancelled, flagi, konflikt, 4 szerokości, zoom 200%, kontrast, viewer) | `yarn build`, potem `node tests/brainstormer/ui_stage05.mjs <playwright-core> <chrome-headless-shell> <plik kont> <scratch>/srcfix <katalog screenshotów> <wrapper WP-CLI>` | exit 0, 71×PASS; screenshoty → `.ai-workflow/ui-reference/stage05/` |
| Integracja etapu 06 (sesja, sekcje, pytania i wersje, kolejność, zestaw i zatwierdzenie, odpowiedzi empty/answered/unknown/not_applicable, konflikt + 3 procesy równolegle, braki, AI fixture → pytanie, eksport zakres/SHA/niezmienność, duplikacja z/bez odpowiedzi, restart w nowym procesie, role, IDOR, archiwum, audyt) | `WP eval-file tests/brainstormer/discovery_integration.php <wrapper WP-CLI>` (`keep` = bez sprzątania) | `Success: 57 testów PASS` |
| HTTP etapu 06 (CSRF, walidacja, wersja pytania, konflikt lock_version/set_version, kolejność, warsztat i konflikt odpowiedzi, sugestie, eksport + pobranie z SHA, duplikacja, AI fixture z sesji, viewer, IDOR, usunięcie z potwierdzeniem) | `bash tests/brainstormer/http_discovery.sh <plik kont> <scratch>/hd <wrapper WP-CLI>` | `SUMMARY pass=39 fail=0` |
| UI etapu 06 (klawiatura, stany, konflikty w dwóch kartach, 10 widoków × 4 szerokości, zoom 200%, kontrast, viewer) | `yarn build`, potem `node tests/brainstormer/ui_stage06.mjs <playwright-core> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper WP-CLI>` (`BSTORM_KEEP=1` = bez sprzątania) | exit 0, 90×PASS; screenshoty → `.ai-workflow/ui-reference/stage06/` |
| Integracja etapu 07 (wymiana FigJam: odrzucenia pliku, nowe/bez zmian/konflikt, idempotencja i batch_mismatch, złośliwy tekst, zmiana pytania z decyzją, nieaktualny podgląd, usunięte node/pusta karteczka, eksport częściowy i wznowienie, przejęcie przerwanego zastosowania, audyt) | `WP eval-file tests/brainstormer/figjam_integration.php` (`keep` = bez sprzątania) | `Success: 39 testów PASS` |
| Rdzeń pluginu FigJam + round-trip fixture z aplikacją (board w pamięci: awaria i wznowienie, obce node, ochrona edycji, konflikt, missing, duplikaty, collect) | `node tests/brainstormer/figjam_connector.mjs <wrapper WP-CLI> <katalog roboczy>` (bez argumentów = tylko rdzeń) | `RESULT 36/36 PASS`; w katalogu: export*/import*.json, roundtrip-evidence.json |
| Kontrakt wymiany v1 (jsonschema Draft 2020-12 ↔ walidator PHP, 22 mutacje) | `<venv>/bin/python -I tests/brainstormer/figjam_contract.py resources/figjam/discovery-exchange.v1.schema.json <katalog z round-tripu> <wrapper WP-CLI> tests/brainstormer/figjam_contract.php` (wymaga `jsonschema`) | `RESULT 27/27 PASS` |
| HTTP etapu 07 (zakładka, eksport + nagłówki pobrania, upload/wklejenie, podgląd bez zapisu, plan_hash, konflikt, odrzucenia, CSRF, viewer, IDOR, 405) | `bash tests/brainstormer/http_figjam.sh <plik kont> <scratch>/hf <wrapper WP-CLI>` | `SUMMARY pass=31 fail=0` |
| UI etapu 07 (headless: eksport → pobranie, import → podgląd → zastosowanie z klawiatury, konflikt, odrzucenie, 4 szerokości, zoom 200%, kontrast, viewer, ekran pluginu) | `yarn build`, potem `node tests/brainstormer/ui_stage07.mjs <playwright-core> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper WP-CLI> <katalog roboczy>` | exit 0, 36×PASS; screenshoty → `.ai-workflow/ui-reference/stage07/` |
| Integracja etapu 08 (fixture: dwie sprzeczne odpowiedzi app vs FigJam, puste pytanie, „nie wiadomo”, nieznane źródło, ustalenie zespołu, „nie dotyczy”; edycja, akceptacja + podwójne kliknięcie, przejęcie przerwanej, batch z konfliktem wersji, rebase, historia wiedzy, snapshot do strategii, oryginały odpowiedzi, audyt) | `WP eval-file tests/brainstormer/synthesis_integration.php` (`keep` = bez sprzątania) | `Success: 55 testów PASS` |
| HTTP etapu 08 (zakładka Synteza, idempotentne utworzenie, przegląd z pochodzeniem, XSS, edycja z wersją i nieznanym źródłem, akceptacja ×2, odrzucenie sprzeczności, batch, snapshot, CSRF, viewer, IDOR, 405) | `bash tests/brainstormer/http_synthesis.sh <plik kont> <scratch>/h08 <wrapper WP-CLI>` | `SUMMARY pass=30 fail=0` |
| UI etapu 08 (headless: synteza z klawiatury, przegląd, błąd, edycja Enterem, Enter w polu nie akceptuje, dblclick, batch z klawiatury, snapshot, filtr pusty, 4 szerokości, 200%, kontrast, viewer) | `yarn build`, potem `node tests/brainstormer/ui_stage08.mjs <playwright-core> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper WP-CLI> <katalog roboczy>` | exit 0, 45×PASS; screenshoty → `.ai-workflow/ui-reference/stage08/` |
| Integracja etapu 09 (UX tylko z małą/niepełną wiedzą, szablon i schemat, fixture journey/IA/persona, obniżenie persony, rekomendacje, akceptacja zbiorcza ×2, zależności i stale właściwych sekcji, poprawka ręczna + lock, regeneracja z diffem / odrzucenie / konflikt base, historia i SHA, izolacja projektu B i foreign_ref, injection, role, audyt) | `WP eval-file tests/brainstormer/strategy_ux_integration.php` (`keep` = bez sprzątania) | `Success: 41 testów PASS` |
| HTTP etapu 09 (zakładka UX, idempotentne utworzenie, snapshot B → 422, kolejka → podgląd, akceptacja ×2, poprawka: bez zmian / 409 / persona 422, XSS, historia, CSRF, viewer, IDOR, PUT/DELETE bez zmian) | `bash tests/brainstormer/http_strategy_ux.sh <plik kont> <scratch>/h09 <wrapper WP-CLI>` (fixture `strategy_fixture.php`, formularz `form_post.py`) | `WYNIK: PASS=28 FAIL=0` |
| UI etapu 09 (headless: utworzenie z klawiatury, kolejka → podgląd, dblclick akceptacji, bloki journey/IA/rekomendacje, poprawka, konflikt w dwóch kartach, błąd persony, historia, 4 szerokości, 200%, kontrast, viewer) | `yarn build`, potem `node tests/brainstormer/ui_stage09.mjs <playwright-core> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper WP-CLI> <katalog roboczy>` | exit 0, 51×PASS; screenshoty → `.ai-workflow/ui-reference/stage09/` |
| Integracja etapu 10 (marketing bez UX z częściową wiedzą bez baseline; budżet: waluta/okres/założenia; KPI cel vs wartość rzeczywista; 0 połączeń HTTP i brak API reklamowych w kodzie; regeneracja sekcji i zmiana wspólnej wiedzy bez nadpisania ręcznych poprawek; wspólny snapshot UX + marketing; izolacja, typy, role, injection) | `WP eval-file tests/brainstormer/marketing_integration.php` (`keep` = bez sprzątania) | `Success: 36 testów PASS` |
| HTTP etapu 10 (moduł i zakładka, utworzenie bez UX ×2, brak baseline, typ w adresie → 404, kolejka → podgląd, akceptacja ×2, KPI 422 ×2 → zapis ze źródłem, budżet bez zmian / bez waluty, CSRF, viewer, IDOR) | `bash tests/brainstormer/http_marketing.sh <plik kont> <scratch>/h10 <wrapper WP-CLI>` (fixture `marketing_fixture.php`) | `WYNIK: PASS=24 FAIL=0` |
| UI etapu 10 (headless: moduł, utworzenie z klawiatury, brak baseline, podgląd, dblclick akceptacji, KPI/budżet/lejek/kampania, oznaczenia propozycji, błąd KPI, formularz budżetu, 4 szerokości, 200%, kontrast, viewer) | `yarn build`, potem `node tests/brainstormer/ui_stage10.mjs <playwright-core> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper WP-CLI> <katalog roboczy>` | exit 0, 57×PASS; screenshoty → `.ai-workflow/ui-reference/stage10/` |
| Integracja etapu 11 (edytor: zapis z lock, 409, sekcje własne, duplikacja z nowymi ID, przenoszenie, układ, szkic z brakami, XSS, refs/baseline, restore jako nowa rewizja, AI planszy — akcje, diff, konflikt hash, Discovery, izolacja, role) | `WP eval-file tests/brainstormer/editor_integration.php` | `Success: 32 testów PASS` |
| HTTP etapu 11 (edytor UX/marketing, stan JSON, CSRF nonce, 405/400, zapis + ponowny odczyt DB, 409 z wersją serwera, XSS, viewer 403, IDOR/typ, obraz, restore 409/403/303, AI reject/accept/409) | `bash tests/brainstormer/http_editor.sh <plik kont> <scratch>/h11 <wrapper WP-CLI>` (fixture `editor_fixture.php`) | `WYNIK: 24 PASS, 0 FAIL` |
| UI etapu 11 (headless: wspólny edytor, klawiatura, autosave, undo/redo, duplikacja/przenoszenie, sekcja własna, błąd sieci, reload, zmiana strony, dwie sesje — scalenie i wybór wersji, AI diff/odrzucenie/akceptacja/konflikt, podgląd, przepełnienie, zmiana wiedzy, viewer, 4 szerokości, zoom, wylogowanie) | `yarn build`, potem `node tests/brainstormer/ui_stage11.mjs <playwright-core> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper WP-CLI> <katalog roboczy>` | exit 0, 31×PASS; screenshoty → `.ai-workflow/ui-reference/stage11/` |
| Integracja etapu 12 (assety prywatne i IDOR; macierz tła color/gradient/image, crop/focal/overlay, kontrast; zmiana globalna z wyjątkiem, lock, reset; parzystość PHP↔JS; eksport PDF: strony/kolejność/ukryte, polskie znaki, tabele/persona/SWOT/IA/journey, escapowanie, snapshot przy edycji, starsza rewizja, restart joba, anuluj/ponów, brak assetu/fontu, overflow, niekompletny blok, duży dokument, timeout i zawieszony renderer, retencja, izolacja sieci/file:///JS, env bez sekretów) | `WP eval-file tests/brainstormer/export_integration.php <katalog roboczy>` (`keep` = bez sprzątania; zostawia `sample-ux.pdf`, `sample-marketing.pdf`) | `Success: 43 testów PASS` |
| HTTP etapu 12 (szablony: CSRF, podgląd bez zapisu, zastosowanie z lock, 409, reset, wstrzyknięcie w kolor, viewer; zasoby: upload JSON, nonce, SVG, podgląd z CSP, IDOR, URL uploads; eksport: CSRF, viewer, idempotencja, stan JSON bez treści, pobranie z SHA i nagłówkami, IDOR ×6, 405, 409, anuluj/ponów) | `bash tests/brainstormer/http_export.sh <plik kont> <scratch>/h12 <wrapper WP-CLI>` (fixture `editor_fixture.php`) | `SUMMARY pass=36 fail=0` |
| UI etapu 12 (headless: tło planszy z uploadem, focal, nakładka; zakres zmiany dokumentu z wyjątkiem; kontrast; reset; klawiatura; Szablony podgląd → zastosowanie; Eksport z edytora z zapisem, zlecenie klawiaturą, polling, pobranie; overflow → link do planszy; viewer; 4 szerokości) | `yarn build`, potem `node tests/brainstormer/ui_stage12.mjs <playwright-core> <chrome-headless-shell> <plik kont> <katalog screenshotów> <wrapper WP-CLI> <katalog roboczy>` | exit 0, 22×PASS; screenshoty → `.ai-workflow/ui-reference/stage12/` |
| Przegląd stron PDF (rasteryzacja pdf.js w headless Chromium + tekst stron) | `node tests/brainstormer/pdf_pages.mjs <katalog z node_modules playwright-core + pdfjs-dist> <chrome-headless-shell> <plik.pdf> <katalog wyjściowy> [skala]` | JSON: pages, sizes (960×540), text; PNG każdej strony |
| Parzystość motywu PHP↔JS | uruchamiane z `export_integration.php` (T11) przez `node tests/brainstormer/theme_parity.mjs <plik.json>` | identyczne źródło, warstwy CSS, tekst, kontrast |
| Renderer i retencja | `WP bstorm exports renderer` ; `WP bstorm exports cleanup` | „Renderer i fonty dostępne.” ; liczba wygasłych PDF i katalogów tymczasowych |
| Stan AI / kontrakt live | `WP bstorm ai status` ; `WP bstorm ai contract` | status bez wartości sekretów; kontrakt bez pełnej konfiguracji → NOT_RUN, exit 2 |
| Worker jobów | `WP bstorm jobs work --drain --timeout=60` ; `WP bstorm jobs list` ; `WP bstorm jobs recover` | joby `succeeded`/jawne `failed` |
| E2E obu wariantów workflow (etap 13) | `WP eval-file tests/brainstormer/e2e_workflows.php <fixtures> <katalog wyjścia>` | `Success: 23 testów PASS`; 3 PDF w katalogu wyjścia (przegląd: `node tests/brainstormer/pdf_pages.mjs …`) |
| Stronicowanie list (HTTP) | `bash tests/brainstormer/http_pagination.sh <konta> <katalog> <wrapper WP-CLI>` | `SUMMARY pass=11 fail=0` |
| Restart workera (SIGKILL) | `bash tests/brainstormer/worker_restart.sh <wrapper WP-CLI bez WP-Cron> <fixtures> <katalog>` | `SUMMARY pass=6 fail=0`; wrapper musi definiować `DISABLE_WP_CRON` (auto_prepend), inaczej WP-Cron wykona job przed testem |
| Pomiar datasetu | `WP eval-file tests/brainstormer/perf_dataset.php setup <state.json> <fixtures>` → `measure <state.json> <result.json>` → `bash tests/brainstormer/perf_http.sh <konta> <state.json> <katalog>` → `cleanup` | JSON z czasami i liczbą zapytań; budżet w `AUDIT.md` |
| Sprzątanie danych testowych | `WP eval-file tests/brainstormer/cleanup_test_projects.php TEST-S03` | prefiks musi zaczynać się od `TEST-` |

Wrapper WP-CLI = skrypt poza repo wywołujący `php -d mysqli.default_socket=… wp --path=…` (socket LocalWP). Test timeoutu używa `BSTORM_TEST_PARSER_SLEEP` — honorowane tylko w środowisku `local`/`development`.

`playwright-core` instalowany poza repo (scratch: `npm i playwright-core`, użyto 1.65.0). Binarka chrome-headless-shell z cache Playwright **nie jest stabilna** (1248 → 1254 między etapami) — używać `ls -d ~/Library/Caches/ms-playwright/chromium_headless_shell-*/…` i zapisywać wersję w raporcie; przypięcie zrealizowane w etapie 12: `playwright-core` 1.65.0 w `devDependencies`, chrome-headless-shell 158.0.8127.18 (rewizja 1254) w `resources/pdf/renderer.json` — renderer odrzuca inną wersję (`renderer_version`). `pdfjs-dist` (przegląd stron PDF) instalowany tylko w scratch.

## Do dodania później
- PHPUnit/Pest, jeśli właściciel zgodzi się na zależność dev (dziś testy przez `wp eval-file`).
