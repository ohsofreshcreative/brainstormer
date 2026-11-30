# SOURCE_INGESTION — materiały klienta (etap 03)

Materiał = dane, nie instrukcje. Nic z materiału nie jest wykonywane, renderowane jako HTML ani wysyłane do AI automatycznie (`sources.ai_allowed = 0`; zgoda per materiał dopiero w etapie wiedzy/AI).

## Przepływ
1. **Upload** (`POST /brainstormer/projekty/{uuid}/materialy`, nonce `bstorm_project_{id}`) → `SourceService::upload`.
   - Autoryzacja: `ProjectPolicy::canEdit` + projekt `active` (archiwum → 409). Viewer → 403, brak członkostwa → 404.
   - `UploadValidator` (kolejność): kod błędu PHP → rozmiar (≤ 25 MiB, 413) → allowlista rozszerzeń `pdf, txt, md, png, jpg, jpeg, webp` → MIME z treści (`finfo`) musi zgadzać się z rozszerzeniem → sygnatura (`%PDF-`, PNG, JPEG, RIFF/WEBP) → HTML/SVG/XML zawsze odrzucone (także pod innym rozszerzeniem) → obrazy: `getimagesize` ≤ 20000 px/bok i ≤ 40 MP (413) bez dekodowania pikseli → tekst: UTF-8, bez NUL, bez znaczników na początku.
   - Nazwa: `safeName()` = basename + `sanitize_file_name`, bez `..`, `/`, `\`, ≤ 120 znaków. Służy wyłącznie do wyświetlenia i `Content-Disposition`; **plik na dysku nazywa się `{version_uuid}.bin`**.
   - Limity projektu: ≤ 100 materiałów, ≤ 100 MiB łącznie, ≤ 20 wersji/materiał.
2. **Storage prywatny**: `Config::storageDir()` = stała `BSTORM_STORAGE_DIR` albo `dirname(ABSPATH)/bstorm-storage` (lokalnie `app/bstorm-storage`, poza webrootem). `SourceStorage::root()` odmawia ścieżki pod `ABSPATH`. Katalogi 0700, pliki 0440, klucz `projects/{project_uuid}/{version_uuid}.bin`, zapis nigdy nie nadpisuje. `path()` waliduje klucz regexem i `realpath` w obrębie roota. Zapisywany SHA-256.
3. **Job** `parse_source`, klucz idempotencji `parse:{version_uuid}` (UNIQUE `project_id, idempotency_key`). Upload nie parsuje w żądaniu HTTP.
4. **Worker**: `wp bstorm jobs work [--drain] [--max-jobs=N] [--timeout=60]` — każdy job w osobnym procesie PHP (`memory_limit=512M`), twardy limit czasu → `kill -9`, heartbeat co 10 s (lease ≥ timeout + 30 s). Fallback WP-Cron `bstorm_run_jobs` (co minutę, w procesie, budżet czasu). Lease 120 s; osierocony job → kolejka z backoffem albo `failed` po 3 próbach; jeden działający job danego typu na projekt.
5. **Parser** (`ParseJobHandler`): weryfikuje, że wersja należy do projektu joba (inaczej `invalid_target`), nie jest usunięta, a SHA-256 pliku = zapisany (inaczej `integrity`). Fragmenty zapisywane w transakcji z wymianą poprzednich → ponowienie nie duplikuje (dodatkowo UNIQUE `version, page, fragment_index`). **Oryginał tylko czytany.**

## Statusy odczytu
| Status | Znaczenie w UI |
|---|---|
| `pending`/`queued`/`parsing` | „W kolejce do odczytu” / „Odczyt w toku” (stan loading) |
| `parsed` | cały tekst odczytany |
| `partial` | część: strony bez tekstu, limit stron/tekstu, budżet czasu — powody wymienione |
| `unreadable` | brak tekstu (skan, obraz, uszkodzony plik) — **jawnie: „OCR jest niedostępny”**, sugestia notatki |
| `failed` | błąd techniczny (timeout, brak parsera PDF, integralność) — przycisk „Ponów odczyt” |

Powody (`parse_detail.reasons`): `no_text_layer`, `pages_without_text`, `ocr_unavailable`, `image_no_ocr`, `page_limit`, `text_limit`, `time_budget`, `canvas_tiled`, `raster_unavailable`, `empty_text`, `corrupt`, `encrypted`, `pdf_parser_unavailable`, `timeout`, `crashed`, `integrity`.

## Lokalizacja tekstu (`source_chunks.locator`, JSON)
- TXT/MD: `{"lines":[od,do],"part":n}` — UI: „wiersze 3–4 · część 2”.
- PDF: `{"p":strona}`; canvas: `{"p":1,"tile":[kol,wiersz],"bbox":[x0,y0,x1,y1]}` w pt — UI: „strona 1 · kadr 2×1”.
- Fragment ≤ 2000 znaków; łącznie ≤ 2 000 000 znaków na wersję.

## Limity parsera
100 stron PDF (reszta → `partial/page_limit`), budżet 45 s między stronami (`partial/time_budget`), twardy timeout procesu 60 s, pamięć 512 MB, 3 próby z backoffem 30 s × 2^(n−1).

## Ogromny canvas (np. plansza typu Vakpol)
Strona, której bitmapa przy 150 DPI przekroczyłaby 40 MP, **nie jest rasteryzowana w całości**. `PdfParser::tilePlan` dzieli ją na kadry ≤ 40 MP (dla 150 DPI bok kadru 3035 pt); gdy kadrów byłoby > 400, DPI jest obniżane (min. 36). Tekst jest grupowany po kadrach (współrzędne z warstwy tekstowej), a plan zapisany w `parse_detail.canvas[strona]` z `raster: "not_rendered"`. Renderowanie kadrów do podglądu wymaga renderera (ADR-004) i będzie korzystać z tego samego planu. Test syntetyczny: 20000×12000 pt (≈ 5,8 GP przy 150 DPI) → kadry ≤ 40 MP, brak pliku bitmapy.

## Pobieranie
`GET …/materialy/{uuid}/wersje/{n}/pobierz` — tylko `canView` projektu (inaczej 404, bez ujawniania istnienia), wersja szukana w obrębie projektu. Nagłówki: `Content-Disposition: attachment; filename*=UTF-8''…`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox`, `Cache-Control: private, no-store`, MIME z allowlisty. Zdarzenie `source.download` w audycie (bez treści).

## Nigdy nie ładujemy dowolnych URL
Brak pola „dodaj z URL”; parser nie rozwiązuje linków, obrazów zewnętrznych ani akcji PDF. Tekst trafia do bazy wyłącznie jako dane, wyświetlany przez `{{ }}`.

## Retencja i usuwanie
- Pliki przechowywane do usunięcia materiału/projektu; kopie zapasowe lokalne (poza repo) — rotacja 14 dni (ADR-001).
- Usunięcie materiału wymaga wpisania jego nazwy; blokowane (409 `source_in_use`), gdy materiał ma wpisy w `source_references` (wiedza, raporty — od etapu 04) — brak osieroconych źródeł.
- Skutek: status `deleted`, fragmenty usunięte, wersje oznaczone `purged_at`, joby anulowane, pliki wszystkich wersji usunięte z dysku; w audycie zostaje `source.delete` (identyfikatory, bez treści).
- Projekt archiwizowany (nie usuwany) w tym etapie; archiwum blokuje upload i zmiany.

## Ograniczenia (jawne)
- **OCR niedostępny** (brak tesseract) — skany i obrazy: `unreadable` + powód w UI.
- Ekstrakcja tekstu PDF: `smalot/pdfparser` (ADR-004). Bez biblioteki w `vendor/` job PDF kończy się `failed/pdf_parser_unavailable` z komunikatem w UI — nigdy fałszywym sukcesem.
- Rasteryzacja kadrów niedostępna (brak poppler/Ghostscript) — `raster_unavailable`, plan kadrów zapisany.
