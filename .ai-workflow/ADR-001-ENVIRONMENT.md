# ADR-001 — Środowisko, dane, uprawnienia, jobs, backup, limity

Status: accepted (lokalnie) · Data: 2026-11-09 · Dowody: AUDIT.md, STAGE-00.json

## Kontekst
Brainstormer ma niezależny LocalWP (`/Users/Arek/Websites/brainstormer`, DB `local`, `http://brainstormer.local`). Motyw jest starterem strony WWW bez kodu aplikacji. FPM ma `pm.max_children = 2`.

## Decyzje

1. **Lokalizacja kodu**: aplikacja w motywie Sage pod namespace `App\Brainstormer\` (`app/Brainstormer/{Domain,Http,Jobs,Policies,Repositories,Console}`), widoki `resources/views/brainstormer/`. Istniejące bloki WWW nienaruszane. Powłoka aplikacji pod `/brainstormer/` (rewrite + `template_redirect`), wymaga zalogowania.
2. **Dane**: tabele `{$wpdb->prefix}bstorm_*` (dziś `wp_bstorm_*`), InnoDB, utf8mb4, PK `BIGINT` + kolumna `uuid CHAR(36)` UNIQUE dla zasobów eksportowanych (pytania, odpowiedzi, bloki, strony). Każda tabela domenowa ma `project_id` + indeks `(project_id, status)` / `(project_id, position)`. Wstępne tabele: projects, project_members, source_assets, source_notes, knowledge_items, knowledge_revisions, knowledge_snapshots, discovery_sessions, questions, answers, figjam_bindings, figjam_node_map, sync_batches, jobs, generation_proposals, documents, document_revisions, assets, export_jobs, activity_events, stage_progress. Ostateczne nazwy w 01.
3. **Migracje**: własny migrator addytywny (klasy `app/Brainstormer/Database/Migrations/MNNNN*.php` — zmiana względem pierwotnego `database/migrations`, aby korzystać z autoloadu PSR-4, tabela `wp_bstorm_migrations`, opcja `bstorm_schema_version`), idempotentny (ponowne uruchomienie = no-op), bez `DROP`/`TRUNCATE`. Uruchamiany komendą WP-CLI `wp bstorm migrate` (nie Acorn). Każda migracja poprzedzona backupem (pkt 6) i weryfikacją restore na `bstorm_restore_test`.
4. **Uprawnienia**: capabilities `bstorm_access`, `bstorm_manage_projects`, `bstorm_edit_project`, `bstorm_read_project`; role `bstorm_strategist` (edycja) i `bstorm_viewer` (odczyt); administrator ma wszystkie. Dostęp do zasobu = capability **i** wiersz w `project_members` (role owner/editor/viewer). REST namespace `brainstormer/v1` z `permission_callback` + nonce `wp_rest`; zapisy z wersją (If-Match → 409).
5. **Jobs**: własna trwała tabela `wp_bstorm_jobs` (status queued/running/succeeded/failed/cancelled, `idempotency_key` UNIQUE per projekt, `attempts`, `lease_until`, `heartbeat_at`, `progress` tylko z trwałego zapisu, `result_ref`, `error_code`). Claim atomowym `UPDATE … WHERE status='queued' AND (lease_until IS NULL OR lease_until < NOW())`. Wykonanie:
   - główny worker: `wp bstorm jobs work` (proces CLI, poza FPM; uruchamiany przez operatora/launchd),
   - fallback: WP-Cron (`bstorm_run_jobs` co minutę, 1 job/tick, limit czasu < 50 s),
   - przeglądarka tylko tworzy job i odpytuje status (REST) — zamknięcie karty nie przerywa joba; osierocone joby (lease wygasł) wracają do kolejki z backoffem; concurrency 1 na projekt dla AI/PDF.
   Odrzucono: illuminate/queue (wymaga osobnej konfiguracji połączenia DB w Acorn i i tak workera CLI; mniej przejrzyste statusy dla UI), Action Scheduler (nowa zależność, brak Woo).
6. **Backup/restore**: `mysqldump --single-transaction --routines --triggers local` do katalogu poza repo i webrootem (`/Users/Arek/Websites/brainstormer/backups/`, chmod 700 — do utworzenia w 01), restore na `bstorm_restore_test`, porównanie liczby tabel/wierszy/`CHECKSUM TABLE`, potem `DROP` testowej bazy. Procedura sprawdzona w 00 (dump 487 814 B, 12/12 tabel, checksum wp_posts zgodny).
7. **Prywatny storage**: `/Users/Arek/Websites/brainstormer/app/bstorm-storage/` (poza `public/`), stała `BSTORM_STORAGE_DIR`; pliki serwowane tylko przez autoryzowany endpoint ze sprawdzeniem członkostwa, nazwy losowe (UUID), bez oryginalnej nazwy w ścieżce.
8. **Limity (propozycja, właściciel może zmienić)**: upload 25 MiB/plik, 100 MiB/projekt; typy PDF/TXT/MD/PNG/JPEG/WebP (MIME + sygnatura); parsowanie PDF ≤ 100 stron, raster ≤ 150 DPI i ≤ 40 MP na kadr; AI: domyślnie fixture, live dopiero po ustaleniu dostawcy, limitu tokenów/job i dziennego budżetu; eksport PDF ≤ 80 plansz, timeout 60 s, overflow > 1 px blokuje eksport.
9. **Retencja (propozycja)**: pliki źródłowe do usunięcia projektu; eksporty PDF 30 dni (rewizja pozostaje, PDF można odtworzyć); logi jobów 90 dni bez treści dokumentów; backupy lokalne 14 dni.

## Decyzje otwarte (C4)

| Decyzja | Wpływ | Właściciel | Warunek wznowienia |
|---|---|---|---|
| Kto uruchamia migracje i workera (`wp bstorm migrate`, `jobs work`) — AGENTS.md zabrania agentowi komend Acorn/build | **Rozstrzygnięte w 01 (interpretacja wykonawcy):** `wp bstorm …` to własne komendy WP-CLI aplikacji, nie Acorn ani build; migracje addytywne uruchamiane przez agenta po backupie i restore testowym, bo etap 01 tego wymaga. `yarn build` / `wp acorn …` nadal wyłącznie użytkownik | użytkownik | Jeśli właściciel nie akceptuje tej interpretacji — zgłosić; migracja 0001 jest addytywna, backup `backups/local-20261109-pre0001.sql` |
| Ghostscript dla `spatie/pdf-to-image` vs alternatywa (pdf.js w headless Chromium) | parsowanie/rasteryzacja PDF w 03 | właściciel + wykonawca 03 | Decyzja: `brew install ghostscript` lub zgoda na parser oparty o Chromium/pdf.js |
| Dostawca AI, polityka danych, budżet | live AI w 05 | właściciel | Wybór dostawcy, klucz poza repo, limit kosztu |
| Limity i retencja z pkt 8–9 | walidacje w 03/12 | właściciel | Akceptacja lub nowe wartości |
| Prywatny klucz `key` w Git | ryzyko bezpieczeństwa (poza zakresem roadmapy) | właściciel | Decyzja o usunięciu z repo/rotacji |
| Yarn 1.22.22 vs `.yarnrc.yml` | powtarzalność instalacji | właściciel | Potwierdzenie wersji yarn |
