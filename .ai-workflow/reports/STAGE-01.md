# STAGE-01 — Fundament aplikacji i trwały postęp

- Status: **done** (scope: local) · live: not_configured (AI), not_verified (FigJam), API Christie: niedostępne
- Data: 2026-11-09 · Commit bazowy `513488a`, zmiany niezacommitowane · Deploy: nie

## Wynik
Brainstormer działa pod `http://brainstormer.local/brainstormer/` na własnej bazie `local` (tabele `wp_bstorm_*`). Logowanie oparte o WP (`/brainstormer/logowanie`), panel `/brainstormer/postep` z 14 etapami, zależnościami, raportami, testami i blokerami. Status pochodzi wyłącznie z importu `STAGE-XX.json` przez operatora; brak raportu = „Oczekuje”, raport uszkodzony/niespójny = „Raport niepoprawny”, bez procentów. Szczegóły: RUNTIME_BINDING.md, DATA_MODEL.md.

## Zmiany
- `app/Brainstormer/**` — provider, konfiguracja, migrator + `M0001Foundation`, role i `ProjectPolicy`, import/walidacja raportów, router, REST, komendy `wp bstorm`.
- `resources/views/brainstormer/**` — layout bez assetów strony WWW, logowanie, Postęp, komunikaty.
- `functions.php` — jedna linia: rejestracja `BrainstormerServiceProvider`.
- `tests/brainstormer/**` — testy integracyjne, fixture, smoke HTTP, kontrola UI.
- Bez zmian w `resources/css|js`, zależnościach i plikach użytkownika (`package.json`, `style.css`, `vite.config.js`, `yarn.lock`).

## Migracje
`0001_foundation`: migrations, projects, project_members, stage_progress, stage_report_imports, activity_events. Backup `backups/local-20261109-pre0001.sql` → restore testowy zgodny → migracja → ponowne uruchomienia no-op → backup po migracji → restore testowy zgodny.

## Testy
| Test | Wynik |
|---|---|
| `php -l` 63 pliki | PASS |
| Backup/restore przed i po migracji | PASS |
| `wp bstorm migrate` 3× | PASS (kolejne no-op) |
| Integracyjne (role, IDOR, read-only, cofnięcie członkostwa, walidacja raportów) | PASS 26/26 |
| Smoke HTTP | FAIL 22/23 → poprawka → PASS 23/23 |
| UI headless (klawiatura, 4 szerokości) | PASS 12/12 |
| Regresja strony WWW | PASS |
| `yarn build` | NOT_RUN (polityka; brak zmian w assetach) |

Usterki: (1) link wylogowania był podwójnie escapowany (`wp_logout_url()` + Blade) — poprawka `Router::logoutUrl()`; (2) etapy bez raportu miały fałszywą flagę „plik zmienił się od importu” (`$wpdb->prepare()` zapisuje null jako pusty ciąg) — normalizacja w `ProgressRepository::all()`, testy powtórzone.

## Kryteria
C1–C3 PASS, G1–G9 PASS (ograniczenia w JSON: restart bez restartu usługi MySQL; stany empty/unconfigured nie wywołane w przeglądarce; brak stylów do 02).

## Ryzyka
Interpretacja uruchamiania `wp bstorm …` przez agenta (ADR-001), zależności etapów częściowo domyślne, powłoka bez stylów, niestabilna binarka Chromium w cache, konta testowe w lokalnej bazie.

## Wznowienie
Etap 02: design system i workspace — osobny entry Vite dla powłoki, tokeny DESIGN_SYSTEM, sidebar; po zmianach `yarn build` uruchamia użytkownik.
