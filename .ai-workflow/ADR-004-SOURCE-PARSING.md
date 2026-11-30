# ADR-004 — Parsowanie materiałów (PDF, OCR, rasteryzacja)

Status: accepted (zależność zainstalowana przez właściciela) · Data: 2026-11-10

## Kontekst
Etap 03 wymaga tekstu z PDF z lokalizacją strony, obsługi ogromnych plansz (canvas) bez pełnej bitmapy oraz jawnego braku OCR. Na maszynie lokalnej nie ma: poppler (`pdftotext`, `pdftoppm`), Ghostscript, tesseract, qpdf, mutool. Imagick jest, ale bez Ghostscript nie czyta PDF. Bez SaaS (materiały klienta nie opuszczają serwera).

## Decyzja
1. **Tekst PDF: `smalot/pdfparser` (^2.12, LGPL-3.0, czysty PHP)** za interfejsem `PdfTextExtractor` (adapter `SmalotPdfExtractor`). Parser działa wyłącznie w procesie potomnym workera (limit pamięci 512 MB, kill po 60 s) — błędy biblioteki na złośliwych plikach nie dotykają FPM.
   - Stan: zainstalowana (`composer.json`: `smalot/pdfparser ^2.12`). Gdy biblioteki brak (np. niezsynchronizowany `vendor/`), job PDF kończy się jawnie `failed / pdf_parser_unavailable`.
2. **Canvas**: podział na kadry ≤ 40 MP liczony z wymiarów strony i współrzędnych tekstu (bez bitmapy); plan zapisywany do późniejszego renderowania kadrów.
3. **OCR: brak** — status `unreadable` z powodem `ocr_unavailable`; użytkownik uzupełnia treść notatką projektu. Ewentualny OCR (tesseract w workerze) — osobna decyzja.
4. **Rasteryzacja kadrów (podgląd)**: odłożona. Kandydat: chrome-headless-shell z ADR-003 (pdf.js nie jest dostępny offline) albo poppler na serwerze docelowym. Do decyzji `raster_unavailable`.

## Alternatywy odrzucone
- Własny parser PDF — zbyt duża powierzchnia błędów (strumienie Flate, CMapy, fonty Type0).
- `pdftotext` przez `proc_open` — narzędzia nie ma lokalnie; do ponownej oceny na serwerze docelowym (adapter tego samego interfejsu).
- Usługi chmurowe OCR/parsingu — sprzeczne z SAFETY.

## Konsekwencje
- Logika parsera jest testowana dwutorowo: ekstraktor testowy (`sources_integration.php`) oraz realna biblioteka w izolowanym workerze (`pdf_real.php`: valid/scan/mixed/canvas/pages105/corrupt — 13/13 PASS).
- `composer.json`/`composer.lock` commituje właściciel.
