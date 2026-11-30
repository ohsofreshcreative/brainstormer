# ADR-003 — Renderer PDF

Status: accepted, wdrożone w etapie 12 · Data: 2026-11-09, aktualizacja 2026-11-10

## Decyzja
Backend: **headless Chromium (chrome-headless-shell)** uruchamiany przez job (nie w requeście FPM). Próba: Chrome for Testing **156.0.8078.4** (Playwright build `chromium_headless_shell-1248`). W etapie 12 przypiąć wersję w projekcie (`playwright-core` dokładna wersja w `devDependencies` + instalacja `chromium-headless-shell`, ścieżka w `BSTORM_CHROME_BIN`) — dziś binarka jest tylko w cache Playwright użytkownika.

**Dowód z etapu 01:** build 1248 zniknął z cache Playwright użytkownika (obecnie 1234 i 1254 = Chrome for Testing 158.0.8127.18). Wersja renderera zmienia się poza kontrolą projektu — przypięcie w 12 jest obowiązkowe.

Brak alternatyw lokalnych: wkhtmltopdf, weasyprint, Ghostscript, poppler — niezainstalowane. Bez SaaS.

## Kontrakt renderowania
- Wejście: niemutowalny `DocumentRevision` (JSON) → HTML generowany serwerowo z szablonów (brak HTML/JS/URL od klienta). Ten sam JSON co edytor.
- Format: `@page { size: 1280px 720px; margin: 0 }` → **960 × 540 pt** (16:9), `print-color-adjust: exact` dla teł.
- Fonty: Inter (OFL) jako lokalne woff2 wstawiane `data:`; `unicode-range` musi obejmować U+2000–206F (próba 1 wykazała fallback do Arial dla „—”). Walidacja po renderze: lista fontów w PDF ⊆ dozwolone, inaczej FAIL eksportu.
- Assety: tylko przez resolver ID → `data:` URI z prywatnego storage, przypięte do rewizji.
- Izolacja: `--proxy-server=http://127.0.0.1:9 --host-resolver-rules="MAP * ~NOTFOUND"`, osobny `--user-data-dir` per job, timeout 60 s, `--js-flags=--max-old-space-size=256`. Produkcyjnie zamiast `file://` — `setContent` + przechwytywanie requestów (tylko `data:`), aby renderer nie czytał dowolnych plików.
- Overflow: przebieg pomiarowy (skrypt szablonu liczy `scrollHeight - clientHeight` ramki każdej planszy). **Limit: 1 px**. Tabele/listy dzielone na plansze kontynuacji „(cd.)” przed pomiarem; jeśli po podziale cokolwiek przekracza limit → eksport zablokowany z listą plansz. Bez automatycznego zmniejszania fontu.
- Job zapisuje: revision_id, checksum SHA-256, liczbę stron, rozmiar, wynik overflow, wersję renderera.

## Dowody (scratch, dane syntetyczne)
- Wariant bez podziału: overflow 742 px na `table-1` → `export_allowed=false`, PDF nie powstał.
- Wariant z podziałem (10 wierszy/plansza): 0 overflow, PDF 6 stron, wszystkie 960×540 pt, fonty `Inter-Regular`/`Inter-Bold` (po poprawce unicode-range, bez Arial), 34/34 wiersze tabeli, wszystkie znaki `ąćęłńóśźżŻÓŁĆĘŚĄŹŃ` odczytane z tekstu PDF, 1 obraz, tło gradientowe okładki, 108 670 B, SHA-256 `9e6c9611f1ed…`.
- Zasoby: przebieg ~0,2 s, peak RSS procesu głównego ~97–110 MB (`/usr/bin/time -l`; procesy potomne Chromium nie są wliczone — w 12 mierzyć łącznie lub limitować przez worker).
- Sieć: obraz z `https://www.example.com` i `http://127.0.0.1` → `naturalWidth=0` (zablokowane).
- Pliki: `prototypes/pdf/render_trial.py`, `verify_pdf.py`, `trial-summary.json`.

## Wdrożenie (etap 12, 2026-11-10)
- **Przypięcie**: `playwright-core` **1.65.0** (dokładna wersja w `devDependencies`, yarn) i chrome-headless-shell **158.0.8127.18** (rewizja Playwright 1254) zapisane w `resources/pdf/renderer.json`. Wersja jest sprawdzana przy każdym renderze; niezgodność daje `renderer_version` i PDF nie powstaje. Ścieżki: `BSTORM_CHROME_BIN` / `BSTORM_NODE_BIN`, a bez nich cache Playwright dla przypiętej rewizji (`Renderer::locate`).
- Renderer `resources/pdf/render.mjs`:
  - wejście to HTML ze snapshotu eksportu (`ExportHtml`); izolacja zgodnie z kontraktem powyżej, dodatkowo `offline` i `javaScriptEnabled: false`;
  - limit czasu 40 s (`BSTORM_PDF_TIMEOUT`) plus twardy SIGKILL drzewa procesu po stronie PHP;
  - środowisko procesu ograniczone do PATH, HOME i TMPDIR w katalogu joba.
- **Odstępstwo od kontraktu**: brak automatycznego podziału tabel na plansze „(cd.)” przed pomiarem. Overflow > 1 px blokuje eksport z listą plansz, a użytkownik dzieli planszę w edytorze. Spełnia to zasadę „bez cichego ucięcia i skalowania”.
- Kontrola PDF przez smalot/pdfparser: strony = plansze, 960×540 pt, fonty ⊆ Inter, tytuły w tekście. Wyniki w `exports.checks`.
- Dowody: `tests/brainstormer/export_integration.php` (43 PASS), `http_export.sh` (36 PASS), `ui_stage12.mjs` (22 PASS); próbki `samples/stage12/synthetic-*.pdf` i rastry stron `ui-reference/stage12/`. Przewodnik: `PDF_EXPORT_GUIDE.md`.
