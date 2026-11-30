# STAGE-03 — Projekty i materiały klienta

- Status: **done** (zakres: lokalnie)
- Integracje live: AI nieskonfigurowane, FigJam niezweryfikowany, API Christie niedostępne
- Data: 2026-11-10 · commit bazowy `513488a`, zmiany niezacommitowane · deploy: nie

## Wynik
**Projekty**
- Dane: firma, branża, brief i status (aktywny / zarchiwizowany).
- Edycja chroniona przed nadpisaniem: przy równoczesnej zmianie zwraca 409 i pokazuje widok konfliktu.
- Członkowie mają role owner, editor albo viewer. Rola nie może dać więcej, niż pozwalają uprawnienia konta, a ostatniego właściciela nie da się usunąć.
- Notatki mają tę samą ochronę przed konfliktem edycji.
- Lista projektów ma filtry: szukaj, status, branża.

**Materiały klienta**
- Przyjmowane typy: PDF, TXT, MD, PNG, JPEG, WebP.
- Walidowana jest treść pliku, nie tylko rozszerzenie: typ MIME, sygnatura, limity rozmiaru i liczby pikseli. HTML i SVG są zawsze odrzucane.
- Nazwa pliku jest oczyszczana, a na dysku plik nazywa się `{uuid}.bin`.
- Pliki leżą w prywatnym katalogu poza webrootem (uprawnienia 0440, zapisana suma SHA-256).
- Materiał ma wersje.
- Pobieranie wymaga członkostwa w projekcie; w każdym innym przypadku zwraca 404.

**Odczyt tekstu**
- Działa jako trwałe zadanie w osobnym procesie: limit czasu z zabiciem procesu, 3 próby, ponowienie bez duplikatów, przejmowanie zadań przerwanego workera.
- Statusy: `parsed`, `partial`, `unreadable`, `failed`. Każdy niepełny wynik ma podany powód, w tym jawny brak OCR.
- Lokalizacja tekstu: zakres wierszy (TXT/MD), strona (PDF), kadr z obszarem (canvas).
- Ogromny canvas jest dzielony na kadry ≤ 40 MP bez tworzenia bitmapy.

**Usuwanie i AI**
- Usunięcie wymaga wpisania nazwy materiału.
- Usunięcie jest zablokowane, jeśli materiał ma powiązania.
- Materiały nie są wysyłane do AI.

Szczegóły: `SOURCE_INGESTION.md` i `ADR-004-SOURCE-PARSING.md`.

## Migracja
`0002_sources` została zastosowana.
- Backup przed i po migracji: `backups/local-20261109-{pre,post}0002.sql` (uprawnienia 0600, poza repo).
- Testowe odtworzenie z obu backupów dało zgodne wyniki (18 i 24 tabele).
- Drugie uruchomienie migracji niczego nie zmienia.

## Testy (dane syntetyczne)
| Test | Wynik |
|---|---|
| `sources_integration.php` — projekty, członkowie, notatki, walidacja, parser (ekstraktor testowy), zadania, IDOR, usuwanie | 55/55 |
| `http_sources.sh` — prawdziwy upload multipart, CSRF, IDOR, cofnięcie członkostwa, nagłówki pobierania, worker, timeout (3× kill → failed), ponowienie (dup=0), usuwanie | 38/38 |
| `pdf_real.php` — prawdziwy `smalot/pdfparser` w izolowanym workerze: valid, scan, mixed, canvas, pages105, corrupt; oryginały niezmienione | 13/13 |
| `ui_stage03.mjs` — klawiatura, stany, 7 widoków × 4 szerokości, tekst 200%, kontrast, viewer 403/404 | 54/54 |
| Regresja: `integration.php`, `http_smoke.sh`, `ui_check.mjs`, `ui_stage02.mjs` | 26/26, 23/23, 12/12, 84/84 |
| Lint i build: `php -l`, `bash -n`, `node --check`, kompilacja Blade, `yarn build`, `composer validate` | OK |

## Naprawione w trakcie
- `Activity::log`: WordPress zapisywał `object_id` jako liczbę, więc UUID w audycie zamieniał się w `0`. Dodane jawne formaty.
- Dwa testy z etapu 01 dawały fałszywe błędy, więc zawęziłem ich zakres:
  - P9 sprawdza teraz tylko własne projekty testowe;
  - S11 nie liczy znaku „%” w cytowanej treści raportów.

## Ryzyka
- **OCR niedostępny:** treść skanów i obrazów trzeba uzupełnić ręczną notatką.
- **Brak podglądu kadrów:** podgląd rastrowy jest odłożony (ADR-004).
- **WP-Cron jako zapasowy worker** działa w procesie PHP strony, bez twardego zabicia procesu. Na produkcji zalecany systemowy cron z `wp bstorm jobs work`.
- **Limity i retencja** (ADR-001 pkt 8–9) czekają na akceptację właściciela.

## Do zrobienia przez użytkownika
- Commit `composer.json`, `composer.lock` i `public/build/**`.
- Commit nowych plików etapu.

## Następny krok
Etap 04: wspólna baza wiedzy. Ma korzystać z `source_chunks` (lokalizacja tekstu) i `source_references` (blokada usuwania materiałów).
