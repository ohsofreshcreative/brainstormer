# PDF_EXPORT_GUIDE — szablony, tła i eksport PDF (etap 12)

## 1. Szablony (presety)
Pliki `resources/strategy/themes/*.json` (wersjonowane, bez treści i logotypów klienta):

| Preset | Typ | Okładka / otwarcia sekcji | Wnętrze | Akcent |
|---|---|---|---|---|
| `ux-studio` (domyślny UX) | ux | gradient 135° #171525 → #3b2a8c | #ffffff | #7452e8 |
| `ux-light` | ux | kolor #efebfd | #ffffff | #5f3bd9 |
| `marketing-studio` (domyślny marketing) | marketing | gradient 120° #141832 → #6b1543 | #fbf8f4 | #a3195b |
| `marketing-light` | marketing | kolor #fdeef4 | #ffffff | #a3195b |

Kompozycja jest inspirowana układem raportów Vakpol (duży tytuł okładki, numer i tytuł sekcji, stopka z numeracją) i kierunkiem OhSoFresh. Demo i próbki używają wyłącznie danych syntetycznych (`TEST-…`). Branding (`name` ≤ 60 znaków, `footer` ≤ 120 znaków, `numbering`) jest edytowalny tylko jako tekst. Logotypów i dowolnego HTML nie ma.

## 2. Model tła i dziedziczenie
Tło: `{kind: color|gradient|image, color, gradient{angle 0–360, stops 2–4}, image{asset, fit cover|contain, x, y 0–100}, overlay{color, opacity 0–90}?, text auto|light|dark}`.
Walidacja (`Theme::background`):
- kolory tylko `#rrggbb`;
- obraz wyłącznie z UUID assetu tego projektu;
- wartości liczbowe są przycinane do zakresu, a nienumeryczne odrzucane (`background_invalid`, 422).

Kolejność rozstrzygania: **szablon → projekt (`project_themes`, per typ) → dokument (`content.theme`) → plansza (`page.background`)**. Są dwa sloty: `cover` (okładka i otwarcia sekcji) oraz `content` (plansze treści). Źródło każdej wartości pokazuje UI („dziedziczone z: szablon/projekt/dokument”, „własne tło tej planszy”).

- **Zmiana globalna** (strona Szablony albo „Cały dokument” w edytorze) ma najpierw podgląd zakresu: liczbę zmienionych plansz per dokument, wyjątki i nadpisania dokumentu, oznaczenia miniatur oraz 3 plansze przykładowe. Zapis następuje dopiero po potwierdzeniu i chroni go optimistic lock (`theme_changed`, 409).
- **Wyjątki** (`page.background`, `content.theme`) nie są nadpisywane przez zmianę projektu.
- **Reset**: „Przywróć dziedziczenie” (plansza), „Przywróć ustawienia projektu” (dokument), „Przywróć dziedziczenie z szablonu” (projekt). Każdy reset usuwa klucz i nie kopiuje wartości.
- **Kontrast**: liczony w najgorszym punkcie tła (kolor, punkty gradientu, min/max luminancji obrazu, wypełnienie przy `contain`, po nałożeniu overlay).
  - Progi: AA 4,5:1 = ok; 3:1 = „słaby”; poniżej = „za niski”, z alertem.
  - Algorytm jest identyczny w PHP (`Theme::paint`) i JS (`bstorm-theme.js`), co potwierdza test T11.

## 3. Assety (prywatne, przypinane)
- Upload PNG/JPEG/WebP ≤ 10 MB i ≤ 8000 px przez UploadValidator (sygnatura, MIME). SVG i PHP udający obraz są odrzucane.
- Pliki leżą w `bstorm-storage/projects/{projekt}/{uuid}.bin` poza webroot, z deduplikacją SHA-256.
- Podgląd tylko dla członków projektu: `/projekty/{p}/zasoby/{uuid}` z `CSP: sandbox`, `nosniff` i `Cache-Control: private`.
- Obraz użyty w zapisanej rewizji jest przypięty (`kind=pinned` dla obrazów z materiałów). Archiwizacja nie psuje starych rewizji ani eksportów. Obraz bloku z usuniętego materiału jest serwowany z kopii przypiętej.

## 4. Eksport PDF (ADR-003)
Ścieżka: edytor → „Eksport PDF” (najpierw zapisuje bieżące zmiany) → `/{ux|marketing}/{doc}/eksport` → wybór zapisanej rewizji → „Eksportuj PDF”.

1. **Zlecenie** (`ExportService::request`), idempotentne po `request_token`:
   - wymaga uprawnienia edycji;
   - sprawdza SHA rewizji i odrzuca niekompletne bloki (`incomplete_blocks`, 422) oraz dokumenty powyżej 300 plansz;
   - zamraża **snapshot**: treść rewizji, rozstrzygnięty motyw (szablon/projekt/dokument), luminancje, assety z SHA-256 i tytuły stron.
   
   Późniejsza edycja dokumentu ani zmiana szablonu nie zmienia eksportu (test E7).
2. **Job `pdf_export`** (statusy z bazy: queued/running/succeeded/failed/cancelled; etapy: przygotowanie → render → kontrola PDF):
   - fonty Inter z repo jako `data:` woff2 z `unicode-range` (latin + latin-ext + U+2000–206F); brak pliku → `font_missing`;
   - assety z prywatnego storage po kontroli SHA → `data:`, zmniejszane do 2560 px; brak lub zmiana pliku → `asset_missing`;
   - HTML wyłącznie serwerowy (`SlideRenderer`, wspólny arkusz `resources/css/bstorm-slide.css`), CSP `default-src 'none'`, bez skryptów, treść escapowana;
   - renderer `resources/pdf/render.mjs`: Node + `playwright-core` 1.65.0 + chrome-headless-shell **158.0.8127.18** (rewizja 1254, `resources/pdf/renderer.json`); inna wersja → `renderer_version`;
   - izolacja: proxy na nieistniejący port, `MAP * ~NOTFOUND`, `offline`, przechwytywanie żądań (dozwolone tylko `data:`), JavaScript strony wyłączony, `setContent` (bez `file://`), osobny profil i TMPDIR w katalogu joba, środowisko procesu bez sekretów, `--max-old-space-size=256`;
   - limit czasu `BSTORM_PDF_TIMEOUT` (domyślnie 40 s) plus twardy SIGKILL całego drzewa procesu (`renderer_timeout`); przerwanie workera kończy się powrotem do kolejki z tego samego snapshotu, a po wyczerpaniu prób stanem jawnie `failed`;
   - **overflow**: każda `.bs-slide-body` jest mierzona; nadmiar > 1 px blokuje eksport z listą plansz (numer, tytuł, px, link „otwórz w edytorze” → `?plansza=`). Nie ma skalowania fontu ani ucinania, a naprawa odbywa się w edytorze („Podziel planszę”);
   - **kontrola PDF** (smalot/pdfparser): liczba stron = liczba widocznych plansz, każda strona 960×540 pt, fonty ⊆ Inter, tytuły plansz w tekście stron; inaczej `pdf_invalid`.
3. **Wynik**:
   - plik `bstorm-storage/exports/{projekt}/{eksport}.pdf` z uprawnieniami 0440;
   - w eksporcie zapisane: SHA-256, liczba stron, rozmiar, renderer, kontrole i `expires_at`.
4. **Pobranie** (`…/eksport/{uuid}/pobierz`):
   - tylko dla członków projektu, przy zgodności projektu i dokumentu z URL (IDOR → 404);
   - kontrola SHA przed wysłaniem;
   - nagłówki: `attachment`, `no-store`, `nosniff`, `CSP sandbox`, `X-Bstorm-Sha256`.
5. **Anuluj / Ponów** (POST z nonce, tylko edycja): ponowienie używa tego samego snapshotu.
6. **Retencja**: `BSTORM_EXPORT_RETENTION_DAYS` (domyślnie 14). Cron co minutę oraz `wp bstorm exports cleanup` usuwają wygasłe PDF (status `expired`) i katalogi tymczasowe starsze niż 1 h. Katalog joba jest usuwany zawsze, także po błędzie.

## 5. Zasady treści PDF
- 1 widoczna plansza = 1 strona 16:9 w kolejności z dokumentu. Ukryte plansze i sekcje są pominięte.
- Okładka nie ma numeru strony. Otwarcie sekcji pokazuje numer sekcji. Stopka: „marka · tekst”, a po prawej `n / N`.
- Liczby w formacie polskim: przecinek dziesiętny, spacja niełamliwa od 5 cyfr. Format jest identyczny w edytorze i PDF (test E10c).

## 6. Diagnostyka
- `wp bstorm exports renderer`: ścieżki Node i Chrome, wersja, timeout, fonty (bez treści).
- `wp bstorm jobs work --drain` / `jobs list` / `jobs recover`.
- Konfiguracja (wp-config albo env): `BSTORM_CHROME_BIN`, `BSTORM_NODE_BIN`, `BSTORM_PDF_TIMEOUT`, `BSTORM_EXPORT_RETENTION_DAYS`, `BSTORM_EXPORT_FONTS_DIR` (tylko test braku fontu).

## 7. Ograniczenia
- Ustawienia projektu (`project_themes`) nie są częścią rewizji dokumentu. Są wersjonowane własnym `lock_version`, a do eksportu trafiają przez snapshot. Przywrócenie starej rewizji nie przywraca starego szablonu projektu.
- Luminancja obrazu to przybliżenie (siatka 24×24 przez GD). Kontrast tekstu na zróżnicowanym zdjęciu warto potwierdzić wzrokowo; nakładka zawsze go poprawia.
- Binarka Chrome pochodzi z cache Playwright użytkownika. Na serwerze trzeba zainstalować tę samą rewizję (`npx playwright install chromium-headless-shell` dla playwright-core 1.65.0) albo ustawić `BSTORM_CHROME_BIN`, inaczej eksport kończy się jawnym `renderer_unavailable` lub `renderer_version`.
- Brak automatycznego dzielenia tabel na plansze „(cd.)”. Podział robi użytkownik („Podziel planszę”), a eksport blokuje się do tego czasu.
