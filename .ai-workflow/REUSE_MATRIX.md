# REUSE_MATRIX — wymagania vs istniejący kod (etap 00)

Legenda: implemented / partial / missing / untested. Dowód = ścieżka lub polecenie z AUDIT.md.

| Obszar (ARCHITECTURE) | Status | Dowód / co można reużyć | Etap |
|---|---|---|---|
| Sage 11 + Acorn 5 + Blade + Tailwind v4 + Vite | implemented (infrastruktura) | `composer.lock` acorn 5.0.5, tailwind 4.3.5; `php -l` 46/46 OK; build: untested (NOT_RUN — polityka) | 01 |
| Powłoka aplikacji (sidebar, workspace, routing) | missing | Widoki to szablony strony WWW (`resources/views/*`) | 01/02 |
| Design system Brainstormer (tokeny fiolet/ciemny sidebar) | missing | `resources/css/variables.scss` to tokeny serwisu WWW; nie reużywać kolorów | 02 |
| Auth WP users | implemented (WP core) | 1 użytkownik admin | 01 |
| Role/capabilities bstorm_*, ProjectMember | missing | — | 01/03 |
| Tabele `wp_bstorm_*` + migrator | missing | DB ma 12 tabel core | 01 |
| Backup/restore DB | partial | mysqldump/restore przetestowany w 00 (procedura w ADR-001); brak skryptu w repo | 01 |
| Prywatny storage plików | missing | uploads są publiczne | 03 |
| Upload + walidacja MIME/sygnatury | missing | CF7 DnD upload — nie reużywać (formularze publiczne) | 03 |
| Parsowanie PDF/raster | partial | `spatie/pdf-to-image` w composer, Imagick jest, **Ghostscript brak** → nie działa | 03 |
| Jobs (kolejka, statusy, worker) | missing | illuminate/queue dostępne w Acorn, nieużywane; decyzja ADR-001 | 01 |
| AI adapter | missing | wtyczka `ohsofresh-ai-content-importer` — obcy moduł, nie reużywać bez audytu | 05 |
| Discovery / FigJam exchange | partial (kontrakt) | `prototypes/figjam/discovery-exchange.schema.json`, `roundtrip_trial.py` 13/13 PASS (fixture) | 06/07 |
| Knowledge / snapshoty / revisions | missing | — | 04 |
| Edytor plansz, autosave, konflikt 409 | missing | Alpine.js jest w zależnościach (kandydat na interaktywność) | 11 |
| Renderer PDF | partial (próba) | `prototypes/pdf/render_trial.py` PASS; binarka tylko w cache Playwright użytkownika (niepinowana) | 12 |
| Font z polskimi znakami lokalnie | partial | Inter woff2 pobrany do scratch dla próby; w repo jest tylko `resources/fonts/PolySans Bulky Wide.ttf` | 02/12 |
| Bloki ACF serwisu WWW (22 szt.) | implemented, nieistotne dla app | Nie są częścią Brainstormer; pozostawić | — |
| Testy automatyczne (PHPUnit/Pest/Playwright) | missing | brak `tests/`, brak skryptów | 01 |
