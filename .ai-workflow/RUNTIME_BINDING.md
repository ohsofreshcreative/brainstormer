# RUNTIME_BINDING — Brainstormer (etap 01)

| Element | Wartość |
|---|---|
| Katalog projektu (LocalWP) | `/Users/Arek/Websites/brainstormer`, Local run ID `VDDECb6Vy` |
| Root WP | `/Users/Arek/Websites/brainstormer/app/public` |
| Motyw / Git | `app/public/wp-content/themes/brainstormer` (własne `.git`, gałąź `main`) |
| URL aplikacji | `http://brainstormer.local/brainstormer/` → `/brainstormer/postep`, logowanie `/brainstormer/logowanie` |
| REST | `http://brainstormer.local/wp-json/brainstormer/v1/progress` (GET), `/progress/import` (POST, operator) |
| Baza | MySQL 8.4.0, DB `local`, tabele `wp_bstorm_*` |
| Katalog prywatny (poza webrootem i Git) | `/Users/Arek/Websites/brainstormer/app/bstorm-private/` (700) — `test-accounts.json` (600) |
| Backupy (poza webrootem i Git) | `/Users/Arek/Websites/brainstormer/backups/` (700, pliki 600) |
| Źródło raportów postępu | `.ai-workflow/reports/STAGE-XX.json|md` w repo motywu (stała `BSTORM_REPORTS_DIR` może je zmienić) |

## Kod
- Namespace `App\Brainstormer\` w `app/Brainstormer/`, provider `BrainstormerServiceProvider` dopisany w `functions.php` (`withProviders`).
- Widoki `resources/views/brainstormer/` — osobny layout bez `wp_head()`, GTM, Google Fonts i assetów strony WWW.
- Bez nowych zależności Composer/npm i bez zmian w `resources/css|js` (style w etapie 02).

## Konfiguracja lokalna (opcjonalne stałe w `wp-config.php`, poza Git)
- `BSTORM_PRIVATE_DIR` — katalog prywatny (domyślnie `<app>/bstorm-private`).
- `BSTORM_REPORTS_DIR` — katalog raportów (domyślnie `.ai-workflow/reports` motywu).
Sekretów aplikacja w etapie 01 nie wymaga.

## Konta testowe
`wp bstorm test-accounts` tworzy/aktualizuje: `bstorm_test_operator` (bstorm_admin), `bstorm_test_strategist`, `bstorm_test_viewer`, `bstorm_test_noaccess` (subscriber). Hasła losowe, tylko w `bstorm-private/test-accounts.json`; ponowne uruchomienie rotuje hasła. E-maile `@example.invalid`.

## Integracja z Christie
Christie nie udostępnia aplikacji API statusu — nie zbudowano integracji. Postęp = lokalny import plików raportów przez operatora (formularz w panelu, REST lub `wp bstorm progress import --user=<operator>`); panel sygnalizuje, gdy plik raportu zmienił się od ostatniego importu.
