# STAGE-11 — Edytor plansz, autosave i historia

Status raportu: **done** (zakres lokalny).
- live: **not_verified**. AI jest nieskonfigurowane (`not_configured`), więc AI planszy działa w trybie FIXTURE. FigJam ma blocker z etapu 07, który nie dotyczy tego etapu.
- Data: 2026-11-10.

Środowisko:
- LocalWP `http://brainstormer.local/brainstormer/`, MySQL 8.4.0, PHP 8.5;
- git `513488a` (zmiany niezacommitowane);
- testy przeglądarkowe wyłącznie w chrome-headless-shell (Playwright cache 1254), bez widocznych okien.

## Wynik
Raporty UX i marketingowy mają **wspólny edytor plansz**. Każdy zachowuje własny szablon (9 i 12 sekcji) i własne typy bloków. Przewodnik: `.ai-workflow/EDITOR_GUIDE.md`.

- **Układ**:
  - lewa kolumna: sekcje i miniatury (numer, tytuł, ⚠ przepełnienia);
  - środek: plansza 16:9;
  - prawa: inspektor z zakładkami Treść / Układ / Tło (zaślepka etapu 12) / AI;
  - nagłówek: typ, nazwa, status zapisu, rewizja i wersja, cofnij/ponów, podgląd, zoom, historia.
- **Edycja w kontrolowanych układach**:
  - formularz generowany ze schematu bloku dla text/list/card/table/persona/swot/journey/ia/image oraz, w marketingu, kpi/budget/funnel/campaign/channel;
  - układ planszy 1/2/3 kolumny, a per blok span, rozmiar i wyrównanie;
  - bez edytora wektorowego.
- **Struktura**:
  - plansze: dodaj, duplikuj (nowe ID i `copied_from`), ukryj, usuń, przenieś;
  - bloki: duplikuj, przenieś na sąsiednią planszę;
  - sekcje: przestaw, dodaj sekcję własną `custom_…`. Sekcji szablonu nie da się usunąć, tylko ukryć.
  - DnD miniatur ma pełną alternatywę: przyciski oraz Alt+↑/↓.
- **Ochrona pracy**:
  - undo/redo lokalnych zmian;
  - natychmiastowy szkic w `localStorage` (klucz projekt/użytkownik/dokument, czyszczony przy wylogowaniu);
  - autosave z debounce 1,2 s i optimistic lock;
  - statusy saving / saved / error / conflict / readonly; „Zapisano” wyłącznie po 200;
  - 409 otwiera scalenie trójstronne per sekcja z wyborem wersji przy kolizji;
  - keepalive przy wyjściu, a serwer zapamiętuje ID zapisanego szkicu (bez fałszywego konfliktu po powrocie).
- **Historia**: każdy zapis tworzy niemutowalną rewizję (origin `editor`). Przywrócenie tworzy NOWĄ rewizję (origin `restore`) i wymaga nonce i lock.
- **AI planszy** (`page_edit.v1`): Rozbuduj / Skróć / Alternatywa / Generuj z Discovery.
  - Wynik to zawsze propozycja z diffem.
  - Akceptacja kontroluje `base_page_hash` i lock, więc ręczna poprawka wygrywa.
  - Zmiana wiedzy tylko sugeruje zakres (oba raporty), bez automatycznej regeneracji.
- **Read-only** (viewer): edytor bez akcji zapisu i bez nonce. API mutacji zwraca 403.
- **Bez migracji bazy**: nowe pola żyją w JSON `content`, origin mieści się w VARCHAR(20), ID szkiców są w usermeta. Nie dodano nowego frameworka frontendu (vanilla JS), więc ADR nie był potrzebny.

## Kryteria
| ID | Status | Dowód |
|---|---|---|
| C1 | PASS | Ten sam edytor i API dla `ux` i `marketing` z własnymi szablonami (HTTP H1–H2, UI E1–E2, integracja E1/E11) |
| C2 | PASS | Edycja, sortowanie, duplikacja z nowymi ID, przenoszenie bloków, undo/redo i trwała historia na danych z DB, każdorazowo z ponownym odczytem DB (UI K1–K2, S1–S6; HTTP H8, H17, H24; integracja E2–E9, H1–H3) |
| C3 | PASS | Błąd sieci nie pokazuje „Zapisano” i szkic zostaje (N1). Reload odzyskuje (N2), zmiana strony nie gubi (N3). Dwie sesje dają konflikt, scalenie lub wybór wersji (C1–C3, HTTP H9). Restore działa jako nowa rewizja (H14–H17). AI z ręczną zmianą kończy się konfliktem i poprawka zostaje (A4, HTTP H22, integracja A5–A7) |
| C4 | PASS | Klawiatura: miniatury, bloki, Alt+strzałki, skróty (K1, S2). Miniatury z numerem, tytułem i ⚠ (P2). Panele zwijane przy 768/390 i pełny edytor przy 1280/1440, bez poziomego scrolla (V390–V1440). Zoom (Z1), podgląd (P1) |
| G1–G9 | PASS | Wg ACCEPTANCE_CRITERIA: izolacja projektów/IDOR (H12, H13, H21, integracja I1–I2); CSRF (H5, H16); role i read-only (H3, H11, H15, H18, R1); XSS (H10, integracja X1); AI tylko propozycje, bez auto-akceptacji (A1–A3, H19–H23); dane syntetyczne TEST-S11*; brak sekretów w przeglądarce i logach; brak push/deploy; regresja etapów 01–10 bez zmian w wynikach |

## Testy
| Test | Komenda | Wynik |
|---|---|---|
| Integracja etapu 11 | `WP eval-file tests/brainstormer/editor_integration.php` | 32/32 PASS |
| HTTP etapu 11 | `bash tests/brainstormer/http_editor.sh <konta> <scratch>/h11 <WP>` | 24/24 PASS |
| UI etapu 11 (headless) | `node tests/brainstormer/ui_stage11.mjs …` | 31/31 PASS; zrzuty `ui-reference/stage11/` |
| Regresja 01–11 | skrypt `regress.sh` (35 zestawów) | 35/35 exit 0. `ui_stage09` U15 zaktualizowano, bo widok rewizji ma teraz zamierzony formularz „Przywróć”; po zmianie 51/51 |
| Build | `yarn build` | OK (`bstorm-editor` ≈44 kB) |

Usterki wykryte przez testy i poprawione w tym etapie:
- fałszywy konflikt po zapisie keepalive i powrocie na stronę, rozwiązany przez ID szkicu zapamiętane na serwerze;
- etykiety źródeł w inspektorze pokazywały `[object Object]`;
- panele boczne przy 1280/1440 rozciągały stronę, teraz są sticky i przewijane;
- zbyt mała typografia planszy.

## Migracje
Brak (JSON `content`, `revision_origin` VARCHAR(20), usermeta `bstorm_editor_drafts`). Backup i restore nie dotyczą, bo schemat bazy się nie zmienił.

## Ryzyka
- Scalanie konfliktu działa per sekcja: dwie osoby edytujące różne bloki tej samej sekcji muszą wybrać wersję sekcji.
- Keepalive ma limit około 60 KB. Duży dokument przy zamknięciu karty zostaje w szkicu lokalnym i zapisuje się przy kolejnym otwarciu. Inne urządzenie go nie zobaczy.
- Stary formularz poprawki sekcji (etap 09/10) paginuje bloki automatycznie i nadpisuje ręczny podział plansz tej sekcji. Edytor jest głównym narzędziem; do ujednolicenia w etapie 13.
- Obrazy pochodzą wyłącznie z materiałów projektu (brak uploadu z edytora).
- Przepełnienie mierzy się heurystycznie na kontenerze 960 px. Ostateczna kontrola nastąpi przy PDF w etapie 12.
- AI planszy live nie zostało zweryfikowane (tylko FIXTURE).

## Wznowienie
Następny krok: etap 12 — Szablony, personalizacja teł i eksport PDF. Zakładka „Tło” w inspektorze jest gotowym miejscem na tę pracę. Checkpoint: `.ai-workflow/reports/STAGE-11.json`.
