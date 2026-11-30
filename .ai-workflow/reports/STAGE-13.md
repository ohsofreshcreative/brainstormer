# STAGE-13 — QA, stabilizacja i przekazanie

**Status:** done (local) · **live:** not_verified (AI nieskonfigurowane, FigJam bez realnego boardu) · 2026-11-10 · bez commitów, push i deployu

## Zakres wykonany
- **E2E obu wariantów** (`tests/brainstormer/e2e_workflows.php`, 23/23 PASS):
  - A: materiały lokalne → Discovery w aplikacji → synteza → **tylko UX** → edycja, 409, restore → PDF;
  - B: FigJam (fixture boardu) → reimport no-op → **marketing**, potem UX z tego samego snapshotu → zmiana wspólnego faktu: stale w obu raportach, ręczne poprawki bez zmian → restart workera → anulowanie;
  - X: izolacja, viewer, 0 połączeń wychodzących.
  - Przegląd wizualny wszystkich 70 stron trzech PDF: OK (`samples/stage13/`, `ui-reference/stage13/`).
- **Bezpieczeństwo i trwałość:** pełna regresja 43 zestawów, w tym auth, IDOR, CSRF, XSS, limity uploadu i parsera, prompt injection, sieć renderera, konflikty autosave, duplikaty importu i jobów oraz anulowanie. Nowy test `worker_restart.sh` zabija workera SIGKILL w trakcie joba.
- **Backup/restore:**
  - backup pre-0010 poza repo, restore z porównaniem checksumów;
  - dodatkowe środowisko `bstorm_restore_env`: aplikacja (WP-CLI) na odtworzonej bazie, migrate idempotentne, SHA rewizji i snapshotów eksportu zgodne, brak osieroconych rekordów.
- **Wydajność:**
  - dataset syntetyczny: 10 projektów, 50 źródeł, 100 pytań i 100 odpowiedzi Discovery, 2 dokumenty × 30 plansz;
  - zmierzone liczby zapytań, czasy oraz pamięć i czas PDF; budżet (bez SLA) w `AUDIT.md`;
  - stronicowanie list projektów (24 na stronę) i wiedzy (100 na stronę) oraz indeksy z migracji 0010.
- **Dokumentacja:** `USER_GUIDE.md`, `OPERATIONS.md` (komendy wykonane kontrolnie), `RELEASE_READINESS.md`, aktualizacje DATA_MODEL, TEST_COMMANDS i PROGRESS.

## Kryteria
| ID | Status | Dowód |
|---|---|---|
| C1 | PASS | E2E 23/23 z weryfikacją DB, źródeł i PDF; live raportowane jako NOT_RUN, nie PASS |
| C2 | PASS | B7 (hashe bez zmian), A6 (409), X1, P7/K4, worker_restart (brak duplikatów i częściowych zapisów) |
| C3 | PASS | restore + dodatkowe środowisko; resume W0–W5/B8; metryki z opisem datasetu i sprzętu |
| C4 | PASS | RELEASE_READINESS: macierz local/contract/live, blockery z właścicielem i kolejnym krokiem |
| G1 | PASS | zmiany tylko w motywie Brainstormer, bez commitów, push i deployu |
| G2 | PASS | CSRF 403, IDOR 404, XSS (m.in. `?strona=<script>`), viewer bez zapisu |
| G3 | PASS | 0010 po backupie i restore (39 tabel, checksum zgodny), idempotentna |
| G4 | PASS | niezaufane dane, renderer bez sieci, dane wyłącznie syntetyczne |
| G5 | PASS | regresja 43/43 z lintem i `yarn build` |
| G6 | PASS | UI headless na 4 szerokościach z klawiaturą: 631 PASS |
| G7 | PASS | statusy z bazy, licznik „X–Y z N” bez cichego ucinania, logi bez treści |
| G8 | PASS | komplet dokumentacji i raport |
| G9 | PASS | AI FIXTURE, 0 wywołań zewnętrznych, brak zapisu do FigJam |

## Testy
| Test | Wynik |
|---|---|
| e2e_workflows | PASS 23/23 |
| FigJam live round-trip | **NOT_RUN** (blocker operatora, etap 07) |
| `wp bstorm ai contract` | **NOT_RUN** (brak konfiguracji live) |
| http_pagination | PASS 11/11 (pierwszy przebieg: P5 FAIL → poprawka `Paging`) |
| worker_restart | PASS 6/6 |
| backup/restore + dodatkowe środowisko | PASS |
| pomiar datasetu | wykonany, `samples/stage13/perf-*.json` |
| regresja 01–13 + lint + build | PASS 43/43 |

## Migracje
`0010_list_indexes` dodaje tylko indeksy: `projects(status, updated_at, id)` i `sources(project_id, status, updated_at, id)`.
- Backup: `/Users/Arek/Websites/brainstormer/backups/local-20261110-1259-pre-0010.sql`, zweryfikowany restore.
- EXPLAIN po migracji: „Using index” zamiast filesort.

## Blockery live
1. **AI live.** Właściciel: produkt/operator. Kolejny krok: dostawca, zakres danych, budżet, stałe w `wp-config.php`, potem `wp bstorm ai contract`.
2. **FigJam live.** Właściciel: operator. Kolejny krok: testowy board, import pluginu w Figma desktop, scenariusz „Akceptacja live”.

## Ryzyka
Pełna lista jest w `RELEASE_READINESS.md` §4. Najważniejsze:
- pickery projektów ograniczone do 200;
- plakietki pochodzenia drukowane w PDF;
- Chrome z cache użytkownika;
- WP-Cron wykonuje joby;
- brak automatycznej retencji logów;
- usługi Local uruchomione ręcznie;
- plik `key` w Git.

## Runtime i wznowienie
- Model: claude-opus-5-5 (effort domyślny). AI aplikacji: FIXTURE, 0 wywołań zewnętrznych.
- Roadmapa jest zakończona lokalnie. Dalej: blockery live wymienione wyżej. Checkpoint: `reports/STAGE-13.json`.
