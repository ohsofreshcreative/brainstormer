# STAGE-07 — Dwukierunkowa wymiana Discovery z FigJam

Status raportu: **blocked** (zakres lokalny ukończony; kryterium C3 — round-trip live — NOT_RUN) · live: **blocked** · Data: 2026-11-10
Środowisko: LocalWP `http://brainstormer.local/brainstormer/`, MySQL 8.4.0, PHP 8.5; git `513488a` (zmiany niezacommitowane); testy przeglądarkowe w chrome-headless-shell (Playwright cache 1254), wyłącznie headless.

## Wynik

| Zakres | Wynik |
|---|---|
| Kontrakt pliku wymiany v1 (schemat + walidatory PHP i pluginu, zgodność z jsonschema) | ukończony, testy PASS |
| Aplikacja: eksport, import, podgląd, konflikty, idempotencja, mapa node'ów, historia | ukończony, testy PASS |
| Plugin FigJam (`connectors/figjam/`) — rdzeń i UI | zaimplementowany; rdzeń przetestowany na boardzie w pamięci (fixture) |
| Round-trip na prawdziwym boardzie FigJam | **NOT_RUN — blocker operatora** |

## Co powstało

**Schemat wymiany.** Plik `resources/figjam/discovery-exchange.v1.schema.json` (Draft 2020-12, `oneOf`):
- `app_to_figjam`: sesja, sekcje, pytania z UUID i wersją, miejsce na odpowiedź z `base_version`, znane node ID;
- `figjam_to_app`: `batch_id` z pluginu, `source_batch_id`, `file_key`, node ID, tekst pytania i odpowiedzi.

**Aplikacja** (`app/Brainstormer/Figjam/`):
- `Exchange` — walidacja (odwzorowanie schematu), czyszczenie tekstu do zwykłego tekstu i flagi treści wyglądającej na instrukcję lub kod.
- `BoardExport` — plik z zatwierdzonego zestawu (z node ID z mapy, gdy podano klucz boardu), batch z SHA-256 i pobranie z nagłówkami prywatnymi.
- `ImportService` — podgląd, zastosowanie i idempotencja:
  - podgląd: odrzucenie całego pliku przy złym schemacie, wersji, kierunku, zakresie, pytaniu spoza sesji lub duplikacie; klasyfikacja new / changed / conflict / unchanged; zmiany pytań; ostrzeżenia;
  - zastosowanie: wymaga decyzji przy konfliktach i zmianach pytań, sprawdza `plan_hash`, blokuje równoległe zastosowanie i pozwala przejąć przerwane;
  - idempotencja: `UNIQUE(session, direction, batch_id)` i plan liczony z treści.
- `NodeMap` — powiązanie sesji z boardem i mapa obiekt ↔ node (`missing` zamiast usuwania).
- `FigjamController`, zakładka **FigJam** w sesji, widoki `discovery/figjam` i `discovery/figjam-import` (podgląd i rozstrzyganie konfliktów).
- Źródło odpowiedzi `figjam` („Import z FigJam”) jest dostępne tylko dla importu, nie w formularzu ręcznym. Każdy zapis to nowa wersja z `import_batch_id`.

**Migracja `0006_figjam`:**
- tabele `figjam_bindings`, `figjam_node_map`, `figjam_batches`;
- `discovery_answers.import_batch_id`.

**Plugin** (`connectors/figjam/`: `manifest.json`, `code.js`, `ui.html`):
- bez dostępu do sieci, tylko FigJam, `dynamic-page`;
- rdzeń jest czysty (walidacja, plan, zastosowanie, collect), a adapter Figma Plugin API jest odseparowany;
- dotyka wyłącznie własnych node'ów tej sesji (`pluginData bstorm`) i nigdy nie usuwa node'ów;
- edycji uczestników nie nadpisuje bez zgody (konflikt);
- brakujących node'ów nie odtwarza bez zgody;
- duplikaty i sieroty tylko raportuje;
- wznowienie po awarii nie tworzy duplikatów;
- UI wyświetla dane tylko przez `textContent`.

**Dokumentacja:**
- `FIGJAM_CONNECTOR.md` — instalacja pluginu, przebieg, gwarancje, testy, scenariusz live, ograniczenia;
- ADR-002 zaktualizowany;
- DATA_MODEL (stan po etapie 07), TEST_COMMANDS, PROGRESS.

## Kryteria

| ID | Status | Dowód / powód |
|---|---|---|
| C1 | PASS | Aplikacja i plugin wymieniają zatwierdzony schemat v1. Mapowanie pytań i odpowiedzi jest trwałe: UUID w `pluginData`, `figjam_node_map`, node ID w ponownym eksporcie (integracja E4–E6, I2; konektor X1–X6, E1–E5; kontrakt 27/27 — jsonschema i PHP zgodne na plikach z round-tripu i 22 mutacjach) |
| C2 | PASS | Reimport tego samego batcha = no-op, nowy batch z tą samą treścią = bez zmian, ten sam `batch_id` z inną treścią = 409. Konflikt po obu stronach wymaga decyzji, a historia zachowuje wszystkie wersje. Usunięty node to ostrzeżenie i mapa `missing`, bez kasowania. Pusta karteczka nie kasuje odpowiedzi. Eksport częściowy i wznowienie przechodzą bez duplikatów (integracja I3–I5, C1–C4, P1–P2, D1–D3, R1–R4; konektor X2–X3, R2, C1–C3, M1–M3, D1–D2; HTTP F12, F16, F19–F20) |
| C3 | NOT_RUN | Round-trip na prawdziwym boardzie wymaga testowego boardu, zgody operatora na zapis karteczek i importu pluginu w Figma desktop. Testy fixture (board w pamięci) nie zastępują tej akceptacji — patrz Blokery |
| G1 | PASS | Zmiany wyłącznie w motywie Brainstormer (`app/Brainstormer`, `resources`, `connectors/figjam`, `tests/brainstormer`, `.ai-workflow`, `public/build`). Bez zmian w HUNTER, Guesstimate, Fill Me In i Christie. Brak commitów, pushu i deployu |
| G2 | PASS | Nonce na każdym POST (HTTP F4, F8 → 403). Viewer-członek czyta bez formularzy, POST daje 403 (F25–F27, UI U2–U3). Spoza projektu → 404 (F29–F30, UI U1). Pobranie: `attachment`, `no-store`, `nosniff`, `CSP sandbox`, SHA-256. Bez tokenów i bez tokenów w URL |
| G3 | PASS | Migracja `0006_figjam` addytywna i idempotentna (drugi przebieg pomija). Backup przed migracją i po niej, restore testowy zgodny (sekcja Migracje) |
| G4 | PASS | Wyłącznie dane syntetyczne (TEST-S07*, usuwane po testach). Brak zapisu do FigJam i wywołań zewnętrznego AI. Treść karteczek jest daną: czyszczona, flagowana, nigdy wykonywana (integracja I7, HTTP F23, UI P2, G1) |
| G5 | PASS | `php -l` całego `app`, kompilacja widoków przez renderowanie w testach HTTP i UI, `yarn build` OK, pełna regresja w tle (sekcja Testy) |
| G6 | PASS | ui_stage07 36/36: klawiatura (zastosowanie, radio konfliktu), `required` blokuje zapis bez decyzji, błąd pola (`aria-invalid` + `describedby`), `role=alert` przy odrzuceniu, 4 szerokości, zoom 200% bez poziomego scrolla, kontrast ≥ 4.5, ekran pluginu z etykietami |
| G7 | PASS | Stany jawne: zestaw niezatwierdzony, brak wymiany, brak powiązania, podgląd „nic nie zapisano”, częściowo zapisane, odrzucony plik z listą błędów, „live niezweryfikowana” na zakładce |
| G8 | PASS | STAGE-07.md/json zgodne. FIGJAM_CONNECTOR.md nowy. ADR-002, DATA_MODEL, TEST_COMMANDS, PROGRESS zaktualizowane. 15 screenshotów w `ui-reference/stage07` |
| G9 | PASS | Etap 06 done przed startem. Pełna regresja 01–06 plus nowe testy 07 w tle (wynik w sekcji Testy) |

## Testy

| Test | Wynik |
|---|---|
| `figjam_integration.php` | 39/39 PASS |
| `figjam_connector.mjs` (rdzeń pluginu + round-trip fixture z aplikacją) | 36/36 PASS |
| `figjam_contract.py` (jsonschema 4.23.0 ↔ PHP) | 27/27 PASS |
| `http_figjam.sh` | 31/31 PASS |
| `ui_stage07.mjs` (headless) | 36/36 PASS |
| Pełna regresja etapów 01–06 (18 zestawów) | wszystkie PASS: 26, 23, 55, 38, 13, 45, 34, 54, 32, 57, 39, 12, 84, 54, 78, 71, 90 + lint |
| Round-trip live w FigJam | NOT_RUN (blocker) |

### Błędy znalezione i naprawione w trakcie etapu
- **Fałszywy konflikt przy kolejnej edycji tej samej karteczki** (`base_version` na boardzie wskazywał eksport sprzed importu). Wersja w aplikacji pochodząca z tej samej karteczki jest teraz traktowana jako baza.
- **Fałszywy konflikt w pluginie przy re-eksporcie**, gdy aplikacja usunęła znaczniki z odpowiedzi. Plugin porównuje teraz treść po zdjęciu znaczników.
- **`questions: {}` przechodziło walidację PHP** (tablica asocjacyjna nie odróżnia `{}` od `[]`). Dodano kontrolę na dekodowaniu obiektowym; wykrył to test kontraktu.
- **Pobranie pliku zwracało treść z kodem HTTP 404** (trasa aplikacji nie jest zapytaniem WP). Dodano `status_header(200)` w pobraniu FigJam oraz w istniejącym pobraniu snapshotu Discovery z etapu 06 — ta sama, jednolinijkowa przyczyna, wzorzec jak w pobraniu materiałów.
- **Błąd eksportu był niewidoczny przy niezatwierdzonym zestawie** — przeniesiony nad warunkowe gałęzie.
- **Poziomy scroll przy tekście 200%**: siatka liczników w podglądzie przechodzi na `auto-fit` z minimum w `rem`, a podpowiedź pola nie zawiera już długiego, niełamliwego adresu.

## Migracje
- Przed: `backups/local-20261110-0731-pre0006.sql` (648426 B, sha256 `84ac42b9af9bb507…`, 0600). Restore testowy 31 tabel, sumy kontrolne zgodne (6437415625).
- Migracja `0006_figjam` zastosowana (batch 6, 2026-11-10 06:31:08 UTC). Drugi przebieg pominął wszystkie migracje.
- Po: `backups/local-20261110-0731-post0006.sql` (652772 B, sha256 `8be91ed6a6bade06…`). Restore testowy 34 tabel zgodny (4301516081), baza `bstorm_restore_test` usunięta.

## Blokery

| Zakres | Powód | Wymagane działanie |
|---|---|---|
| figjam_live | Brak testowego boardu FigJam i zgody na zapis karteczek; plugin deweloperski wymaga importu w Figma desktop | Operator: wskazać pusty testowy board (link), potwierdzić zgodę na tworzenie i odczyt karteczek w nim, zaimportować `connectors/figjam/manifest.json` (Plugins → Development → Import plugin from manifest). Potem scenariusz z `FIGJAM_CONNECTOR.md` → „Akceptacja live”. Agent nie zapisuje do FigJam przez MCP ani API |

## Ryzyka
- Zachowanie Figma Plugin API nie jest zweryfikowane live, w szczególności:
  - `createSticky`, `createSection`, ładowanie fontów, `findAllWithCriteria`;
  - `figma.fileKey` przy `enablePrivatePluginApi`;
  - pobranie pliku z iframe UI (jest awaryjne „Kopiuj JSON”);
  - poprawność pola `id` w manifeście dla importu deweloperskiego.
- Plugin obsługuje bieżącą stronę boardu. Układ nowych karteczek to prosta siatka.
- Istniejące widoki etapów 04–05 nadal pokazują błąd formularza dwukrotnie (ryzyko z etapu 06; poza zakresem).

## Wznowienie
- Następny krok: etap 08 — Synteza Discovery i przegląd wiedzy.
- Akceptacja live etapu 07 pozostaje otwarta do wykonania po działaniu operatora.
- Checkpoint: `.ai-workflow/reports/STAGE-07.json`.
