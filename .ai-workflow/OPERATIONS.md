# OPERATIONS — przewodnik operatora i wykonawcy (etap 13)

Ten dokument opisuje uruchomienie, konfigurację i utrzymanie Brainstormer. Wszystkie polecenia sprawdzono lokalnie 2026-11-10 (LocalWP, macOS). Szczegóły modułów są w przewodnikach tematycznych, do których prowadzą linki.

`WP` oznacza wrapper WP-CLI z socketem MySQL tej strony Local, np.:
```bash
php -d "mysqli.default_socket=$HOME/Library/Application Support/Local/run/VDDECb6Vy/mysql/mysqld.sock" "$(which wp)" --path=/Users/Arek/Websites/brainstormer/app/public …
```

## 1. Środowisko i ścieżki
| Element | Wartość |
|---|---|
| Strona Local | `brainstormer` (id `VDDECb6Vy`), `http://brainstormer.local`, aplikacja pod `/brainstormer/` (wymaga logowania) |
| Kod | motyw Sage `wp-content/themes/brainstormer`, namespace `App\Brainstormer\` (`app/Brainstormer/`), widoki `resources/views/brainstormer/` |
| Baza | `local` (MySQL 8.4), tabele `wp_bstorm_*`, migracje `wp_bstorm_migrations` (0001–0010) |
| Storage prywatny | `/Users/Arek/Websites/brainstormer/app/bstorm-storage/` (poza webroot i Git): materiały, assety, PDF eksportów; `BSTORM_STORAGE_DIR` |
| Katalog prywatny | `/Users/Arek/Websites/brainstormer/app/bstorm-private/` (konta testowe, katalogi tymczasowe eksportu); `BSTORM_PRIVATE_DIR` |
| Backupy | `/Users/Arek/Websites/brainstormer/backups/` (poza repo, pliki 0600) |
| Raporty etapów | `.ai-workflow/reports/` (import do panelu Postęp); `BSTORM_REPORTS_DIR` |

Uruchomienie: strona Brainstormer w aplikacji Local („Start site”). W etapach 12–13 Local miał tę stronę zatrzymaną. Za zgodą operatora mysqld, php-fpm i nginx uruchomiono wtedy ręcznie w tle z konfiguracji `~/Library/Application Support/Local/run/VDDECb6Vy/`. Po restarcie komputera należy uruchomić stronę normalnie w Local.

## 2. Build, migracje, aktualizacja
```bash
yarn install && yarn build          # assety → public/build (śledzone w Git — commit razem ze zmianą)
WP bstorm migrate                   # migracje addytywne, idempotentne (drugie uruchomienie = no-op)
WP acorn view:clear                 # po zmianie widoków Blade, gdy widać stary widok
```

Przed każdą migracją:
1. Zrób backup.
2. Odtwórz go na bazie testowej i porównaj checksumy (§8).
3. Dopiero wtedy uruchom `WP bstorm migrate`.

## 3. Role i dostęp
| Rola WP | Capabilities | Może |
|---|---|---|
| `bstorm_admin` (i administrator WP) | wszystkie + `bstorm_manage_projects`, `bstorm_manage_progress` | wszystkie projekty, import postępu, zarządzanie |
| `bstorm_strategist` | `bstorm_access`, `read_project`, `edit_project`, `create_projects` | tworzy projekty i edytuje te, w których jest członkiem |
| `bstorm_viewer` | `bstorm_access`, `read_project` | tylko odczyt projektów, w których jest członkiem (pobranie gotowych PDF, podgląd plansz) |

Dostęp do każdego zasobu wymaga capability **i** członkostwa w projekcie (owner/editor/viewer w `project_members`). Sprawdza to serwer przy każdym odczycie i zapisie, także dla plików, eksportów, jobów i assetów. Zasób obcego projektu zwraca 404. Zapisy wymagają nonce (CSRF → 403).

Członków dodaje i usuwa się w projekcie w zakładce „Członkowie”. Cofnięcie członkostwa działa od następnego żądania: znika lista, pobieranie i zapis.

## 4. Worker jobów
Parsowanie materiałów, AI i PDF działają w trwałej kolejce `wp_bstorm_jobs`. Statusy queued/running/succeeded/failed/cancelled pochodzą z bazy, a nie z odpowiedzi HTTP.
```bash
WP bstorm jobs work                 # główny worker (pętla; w produkcji launchd/systemd lub cron co minutę z --drain)
WP bstorm jobs work --drain         # przetwórz kolejkę i zakończ
WP bstorm jobs list                 # stan kolejki (bez treści)
WP bstorm jobs recover              # osierocone joby (wygasły lease 120 s) → z powrotem do kolejki
```
- Każdy job działa w osobnym procesie PHP z limitem pamięci i czasu. Eksport PDF ma własny twardy limit renderera.
- Fallback: WP-Cron (`bstorm_run_jobs` co minutę, 1 job na tick), uruchamiany przy ruchu na stronie i każdym wywołaniu WP-CLI. Na serwerze zalecany jest systemowy cron albo launchd z `jobs work --drain` oraz `DISABLE_WP_CRON`.
- Restart lub zabicie workera nie gubi pracy. Job w trakcie pozostaje `running` do wygaśnięcia lease, potem `recover` (także automatycznie w cron) zwraca go do kolejki. Dowód: `tests/brainstormer/worker_restart.sh`.
- Idempotencja: ponowne zlecenie z tym samym kluczem (upload wersji, synteza, generacja, eksport z `request_token`) nie tworzy duplikatu.

## 5. AI (domyślnie FIXTURE)
Tryb `BSTORM_AI_MODE` przyjmuje wartości `off`, `fixture` (domyślnie lokalnie) albo `live`. Tryb live wymaga **wszystkich** stałych w `wp-config.php` lub w env serwera, nigdy w repo:

`BSTORM_AI_FORMAT`, `BSTORM_AI_ENDPOINT` (https), `BSTORM_AI_API_KEY`, `BSTORM_AI_MODEL`, `BSTORM_AI_PRICE_IN_PER_MTOK`, `BSTORM_AI_PRICE_OUT_PER_MTOK`, `BSTORM_AI_DAILY_BUDGET_USD`, `BSTORM_AI_PROJECT_DAILY_BUDGET_USD`, `BSTORM_AI_DATA_SCOPE_ACK=true`

`BSTORM_AI_DATA_SCOPE_ACK=true` ustawia się dopiero po decyzji właściciela o zakresie danych i polityce dostawcy.

```bash
WP bstorm ai status                 # tryb, stan, braki, klucz: tak/nie (nigdy wartość)
WP bstorm ai contract               # 1 minimalne wywołanie syntetyczne w budżecie; bez konfiguracji → NOT_RUN (exit 2)
```
- Budżet dzienny działa globalnie i per projekt, z rezerwacją przed wywołaniem. Przekroczenie budżetu blokuje generowanie, a nie ucina wyniku.
- Materiały mają flagę „AI dozwolone” (domyślnie wyłączoną).
- Wynik AI to zawsze propozycja z diffem do akceptacji. Nic nie zatwierdza się samo.
- Szczegóły: `AI_CONTRACT.md`. Stan na 2026-11-10: **live nieskonfigurowane** (blocker właściciela).

**Najprościej:** Ustawienia → Integracja AI (administrator). Wybierz dostawcę, wpisz model, wklej klucz, podaj ceny (limity opcjonalne — puste = bez limitu), zaznacz akceptację zakresu danych, ustaw tryb „Połączone” → Zapisz → „Testuj połączenie”. Klucz jest szyfrowany i nie da się go potem podejrzeć; stałe w `wp-config.php` nadal mają pierwszeństwo (AI_CONTRACT §2a).

## 6. Connector FigJam (plik wymiany v1)
- Plugin deweloperski `connectors/figjam/manifest.json` importuje się w Figma **desktop** (Plugins → Development → Import plugin from manifest…).
- Plugin nie ma sieci ani tokenów. Wymiana odbywa się przez plik JSON z podglądem po obu stronach.
- Ponowny import tego samego pliku nie zmienia danych (no-op). Konflikt wymaga decyzji, a usunięta karteczka nie usuwa odpowiedzi.
- Procedura krok po kroku: `FIGJAM_CONNECTOR.md`. Stan: kontrakt lokalny PASS, **live round-trip niezweryfikowany** (wymaga testowego boardu i importu pluginu przez operatora).

## 7. Szablony, tła, wersje i konflikty, eksport PDF
- Szablony i tła działają z dziedziczeniem szablon → projekt → dokument → plansza, z podglądem zakresu przed zapisem: `PDF_EXPORT_GUIDE.md` §1–3.
- Wersje: każdy zapis dokumentu to niemutowalna rewizja z SHA-256, a przywrócenie tworzy nową rewizję. Konflikt dwóch sesji daje 409 z wyborem lub scaleniem i nigdy nie nadpisuje po cichu: `EDITOR_GUIDE.md`.
- Wiedza: rewizje, konflikty źródeł i odłożone zapisy opisuje `KNOWLEDGE_SCHEMA.md`. Zmiana wspólnego faktu oznacza zależne sekcje raportów jako stale, bez zmiany ich treści.
- Eksport PDF wymaga przypiętego renderera: playwright-core 1.65.0 i chrome-headless-shell 158.0.8127.18 (`resources/pdf/renderer.json`). Na nowym serwerze:
  ```bash
  yarn install                                  # playwright-core 1.65.0 (devDependencies)
  npx playwright install chromium-headless-shell  # rewizja 1254 dla tej wersji
  WP bstorm exports renderer                    # „Renderer i fonty dostępne.” albo jawny błąd
  ```
  albo w `wp-config.php` ustaw `BSTORM_CHROME_BIN` i `BSTORM_NODE_BIN`. Inna wersja Chrome kończy się błędem `renderer_version`, a PDF nie powstaje.

## 8. Backup i restore
```bash
SOCK="$HOME/Library/Application Support/Local/run/VDDECb6Vy/mysql/mysqld.sock"
umask 077
mysqldump --socket="$SOCK" -uroot -p --single-transaction --routines --triggers local > /Users/Arek/Websites/brainstormer/backups/local-$(date +%Y%m%d-%H%M)-<etykieta>.sql
# weryfikacja na dodatkowej bazie:
mysql --socket="$SOCK" -uroot -p -e "CREATE DATABASE bstorm_restore_test"
mysql --socket="$SOCK" -uroot -p bstorm_restore_test < <plik>.sql
# CHECKSUM TABLE wszystkich wp_bstorm_* w obu bazach → sumy zgodne; potem DROP DATABASE bstorm_restore_test
```
- Pliki (`bstorm-storage/`) archiwizuje się osobno, np. `tar` z zachowaniem uprawnień. Baza i storage muszą pochodzić z tego samego momentu. Assety i PDF są adresowane z bazy, a SHA-256 jest sprawdzane przy odczycie.
- Uruchomienie aplikacji na odtworzonej bazie (dodatkowe środowisko) polega na zdefiniowaniu `DB_NAME` przed `wp-config.php`, np. przez `auto_prepend_file` w wywołaniu WP-CLI. Następnie: `WP bstorm migrate`, kontrola integralności (SHA rewizji i snapshotów eksportu), `WP bstorm progress show`. Procedurę wykonano w etapie 13 (raport STAGE-13, sekcja Backup/restore).
- Retencja backupów lokalnych (propozycja ADR-001 §9): 14 dni. Usuwanie robi operator ręcznie.

## 9. Retencja i sprzątanie
| Dane | Retencja | Mechanizm |
|---|---|---|
| PDF eksportów | 14 dni (`BSTORM_EXPORT_RETENTION_DAYS`) | cron co minutę i `WP bstorm exports cleanup`; status `expired`, rewizja zostaje, PDF można wygenerować ponownie |
| Katalogi tymczasowe eksportu | do końca joba (zawsze usuwane); osierocone > 1 h | `exports cleanup` |
| Materiały źródłowe i wersje | do usunięcia materiału lub projektu przez uprawnioną osobę | jawna operacja z potwierdzeniem |
| Assety tła | archiwizacja (nie usuwa pliku, bo może być przypięty do rewizji) | biblioteka teł projektu |
| Rewizje dokumentów, wiedzy, odpowiedzi | bez limitu (historia) | — |
| Logi jobów / AI / aktywności | bez treści dokumentów, tokenów i danych osobowych; automatyczne czyszczenie **niewdrożone** (propozycja 90 dni) | do decyzji właściciela |

## 10. Diagnostyka
| Objaw | Sprawdź |
|---|---|
| Job stoi w `queued` | czy działa worker (`WP bstorm jobs list`), czy WP-Cron nie jest wyłączony bez systemowego crona |
| Job „running” bez postępu | lease wygasa po 120 s, wtedy `WP bstorm jobs recover`; heartbeat eksportu w `jobs.heartbeat_at` |
| Eksport `renderer_unavailable` / `renderer_version` | `WP bstorm exports renderer`; instalacja przypiętej rewizji (§7) |
| Eksport `overflow` | lista plansz i nadmiar px w widoku eksportu; „otwórz w edytorze” → „Podziel planszę” |
| `font_missing` / `asset_missing` | pliki `resources/fonts/inter/*.woff2`; asset w storage (SHA niezgodne = plik zmieniony poza aplikacją) |
| AI `ai_unconfigured` (409) | `WP bstorm ai status`: lista brakujących stałych |
| Stary widok po aktualizacji | `WP acorn view:clear`, `yarn build` |
| „Style aplikacji nie są zbudowane” | brak wpisu w `public/build/manifest.json`, więc trzeba uruchomić `yarn build` |
| Postęp etapów nieaktualny | `WP bstorm progress import --user=<operator>`; `WP bstorm progress show` |

Logi PHP i serwera Local są w `/Users/Arek/Websites/brainstormer/logs/`. Komendy diagnostyczne nie wypisują treści dokumentów ani sekretów.

## 11. Testy
Pełna lista komend i oczekiwanych wyników jest w `TEST_COMMANDS.md`. Regresję etapów 01–13 uruchamia się skryptem z sekcji „Regresja” w tym pliku. Testy przeglądarkowe działają wyłącznie headless.
