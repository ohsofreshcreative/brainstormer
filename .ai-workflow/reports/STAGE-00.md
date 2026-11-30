# STAGE-00 — Audyt, architektura i próby techniczne

- Status: **done** (scope: local) · live: **not_verified** (FigJam not_verified, AI not_configured)
- Data: 2026-11-09 · Commit bazowy: `513488a` (brak nowych commitów) · Deploy: nie
- Wznowienie po przerwanej próbie: poprzednia próba nie zostawiła artefaktów (brak `.ai-workflow/` w repo) — etap wykonany od początku.

## Wynik
Środowisko Brainstormer potwierdzone: `/Users/Arek/Websites/brainstormer` (LocalWP `VDDECb6Vy`), WP root `app/public`, motyw/Git `wp-content/themes/brainstormer`, DB `local` (`wp_`, MySQL 8.4.0), `http://brainstormer.local`. Kod aplikacji: **not_existing** — motyw to starter strony WWW (22 bloki ACF). Szczegóły: AUDIT.md, REUSE_MATRIX.md.

Decyzje: ADR-001 (kod w `App\Brainstormer`, tabele `wp_bstorm_*`, migrator addytywny przez WP-CLI, capabilities + membership, trwała tabela jobs z workerem CLI i fallbackiem WP-Cron, prywatny storage poza `public/`, limity, retencja, backup/restore), ADR-002 (plugin FigJam + plik JSON v1), ADR-003 (headless Chromium, 16:9, overflow 1 px blokuje).

## Zmiany
Tylko nowe pliki w `.ai-workflow/` (lista w STAGE-00.json `changed_files`). Zmiany użytkownika w `package.json`, `style.css`, `vite.config.js`, `yarn.lock` nienaruszone.

## Testy
| Test | Tryb | Exit | Wynik |
|---|---|---|---|
| `php -l` 46 plików | local | 0 | PASS |
| `composer validate` | local | 0 | PASS |
| `node --check` JS | local | 0 | PASS |
| `yarn build` | local | — | NOT_RUN (polityka AGENTS.md; brak zmian w `resources/`) |
| Próba PDF (render_trial + verify_pdf) | local | 0 | PASS: unsplit zablokowany (742 px), split 6 stron 960×540 pt, tylko Inter, 34/34 wierszy, polskie znaki komplet |
| Izolacja sieci renderera | local | 0 | PASS |
| Round-trip Discovery JSON | fixture | 0 | PASS 13/13 |
| Backup/restore DB | local | 0 | PASS (12/12 tabel, checksum zgodny) |
| Live FigJam | live | — | NOT_RUN — blocker |

Usterka znaleziona i naprawiona w próbie: zbyt wąski `unicode-range` → fallback Arial dla „—”; poprawka w `render_trial.py`, wymóg walidacji fontów w ADR-003.

## Kryteria
C1–C4 PASS; G1–G9 PASS z zakresem opisanym w STAGE-00.json (G2/G6 — brak zmienionych endpointów/ekranów; G5 — build NOT_RUN jawnie, brak testów automatycznych w repo jako baseline missing).

## Migracje
Brak. Backup `mysqldump` (poza repo) + restore na `bstorm_restore_test` sprawdzone, testowa baza usunięta.

## Blokery i ryzyka
- Live FigJam: potrzebny test board + zgoda operatora (ADR-002).
- Live AI: dostawca/budżet do wyboru przez właściciela.
- Decyzja: kto uruchamia `wp bstorm migrate`/worker (polityka AGENTS.md zabrania agentowi komend Acorn/build).
- Brak Ghostscript (parsowanie PDF w 03), Chromium niepinowany (12), klucz `key` w Git, `pm.max_children = 2`, nieaktualna mapa w AGENTS.md.

## Wznowienie
Następny krok: etap 01 — szkielet `App\Brainstormer`, migrator i tabela jobs wg ADR-001, po decyzji użytkownika o uruchamianiu komend WP-CLI `wp bstorm …`.
