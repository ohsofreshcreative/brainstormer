# STAGE-09 — Generator UX Strategy

Status raportu: **done** (zakres lokalny) · live: **not_verified** (AI: not_configured — generowanie w trybie FIXTURE; FigJam: blocker z etapu 07, nie dotyczy etapu) · Data: 2026-11-10
Środowisko: LocalWP `http://brainstormer.local/brainstormer/`, MySQL 8.4.0, PHP 8.5; git `513488a` (zmiany niezacommitowane); testy przeglądarkowe w chrome-headless-shell (Playwright cache 1254), wyłącznie headless.

## Wynik
Raport **UX Strategy** powstaje samodzielnie z zatwierdzonego snapshotu wiedzy — raport marketingowy nie jest potrzebny. Kontrakt szablonu i schematu: `.ai-workflow/UX_TEMPLATE.md`.

- **Szablon `ux@1`** (`resources/strategy/templates/ux.v1.json`). Dziewięć sekcji w stałej kolejności:
  - podsumowanie;
  - cele, metoda i źródła;
  - persony i potrzeby;
  - insighty i SWOT;
  - customer journey;
  - architektura informacji;
  - user flows;
  - rekomendacje i priorytety;
  - pomiar i kolejne kroki.

  Każda sekcja ma swój cel, dozwolone bloki i kategorie wiedzy. Dokument zapisuje wersję szablonu.
- **Dokument w schemacie `bstorm.page_block.v1`.** Struktura: okładka → sekcje → plansze 16:9 → bloki. To ten sam schemat, którego użyje edytor (etap 11) i PDF (etap 12).
  - Bloki z allowlisty: text, list, card, table, persona, swot, journey, ia, flow, recommendation, image.
  - Bez HTML/SVG z AI: journey, IA i flow to dane renderowane kontrolowanymi partialami.
- **Utworzenie (r1 z szablonu).** Sekcja „Cele, metoda i źródła” jest deterministyczna: metoda, cele z odwołaniami i tabela źródeł (snapshot, data, liczba wpisów, SHA-256). Pozostałe sekcje są puste, ale pokazują braki ze snapshotu.
- **Generowanie** całości albo jednej sekcji przez silnik etapu 05 (kind `ux_strategy` v1, schemat `ux_strategy.v1`).
  - Każda sekcja to osobna propozycja z rewizją bazową i hashem sekcji. Wynik trafia do **podglądu** z diffem i flagami.
  - Dokument zmienia się dopiero po akceptacji: pojedynczej albo zbiorczej, która tworzy jedną rewizję.
  - Konflikt hasha → `conflict`, nic nie zostaje nadpisane.
  - Podwójne kliknięcie → „już zapisane”.
- **Jawność podstaw.** Serwer, a nie AI, liczy dla każdego bloku podstawę (fakty / fakty i hipotezy / hipoteza / założenie bez źródła) i pewność. Pewność sekcji to minimum z jej bloków.
  - Braki i założenia są widoczne w każdej sekcji.
  - Persona deklarowana jako „z badań”, która nie ma za sobą wyłącznie faktów, jest **obniżana do proto-persony** (flaga + ostrzeżenie). Ręczny zapis takiej persony → 422.
  - Każda rekomendacja ma uzasadnienie, priorytet i cel pomiaru; bez nich blok jest odrzucany.
- **Ręczna poprawka sekcji** — prosty formularz na polach bloków:
  - `lock_version`; nieaktualny formularz → 409 z porównaniem, a wpisana treść zostaje w formularzu;
  - zapis bez zmian → „Brak zmian”;
  - odwołania do źródeł zostają zachowane.
- **Zależności i nieaktualność:**
  - `knowledge_dependencies` łączy wpis wiedzy z sekcją (`ux_section`, `{doc}:{key}`);
  - zatwierdzenie nowej rewizji wpisu oznacza jako nieaktualne **tylko zależne sekcje**;
  - akceptacja treści z nowszego snapshotu zamyka znacznik tej sekcji;
  - „Oznacz jako przejrzane” nie zmienia treści.
- **Historia:** rewizje są niemutowalne (pełny JSON + SHA-256, kontrola `intact`) i mają podgląd tylko do odczytu.
- Zakładka **UX Strategy** w projekcie oraz moduł w nawigacji (wybór projektu).

## Kryteria
| ID | Status | Dowód |
|---|---|---|
| C1 | PASS | Raport tworzony samodzielnie, bez marketingu (D1, D5, U1, UI U1). Wszystkie 9 sekcji szablonu w kolejności, schemat zgodny (D1, X2). Źródła: tabela snapshotu (D3), odwołania bloków do wpisów (G5), zależności wpis → sekcja (S1, I5) |
| C2 | PASS | Całość i pojedyncza sekcja jako propozycje w tym samym schemacie (G1, R4). Akceptacja tworzy nową rewizję, propozycja niczego nie nadpisuje (G6, A1–A3). Ręczna poprawka z lock (R1–R2, U16–U17, UI U11–U12). Konflikt base: nic nie nadpisano (R6). Odrzucenie bez zmian (R5). Zakładka AI nie stosuje sekcji bezpośrednio (A4) |
| C3 | PASS | Zmiana wiedzy oznacza jako nieaktualne dokładnie zależne sekcje (S2–S3). Zamknięcie po akceptacji z nowszego snapshotu i po przeglądzie (R7–R8). Małą/niepełną wiedzę widać jako braki i założenia (D4, G5). Persona z hipotez → proto-persona (G3, R3, UI U5). Blok bez źródeł = „założenie bez źródła” (G4, U18b) |
| G1 | PASS | Zmiany tylko w motywie Brainstormer. Bez commitów, pushu i deployu. Nie dotykano HUNTER, Guesstimate, Fill Me In, Christie ani źródeł referencji |
| G2 | PASS | Nonce na POST (U2). Viewer: 403 w serwisach i HTTP (D6, X3, U8, U12), w UI tylko odczyt (U7, U19, V1–V2). IDOR → 404 (I1–I2, I6, U23–U24). Bez dostępu → 403 (U25) |
| G3 | PASS | Migracja 0008 addytywna i idempotentna (drugi przebieg pominięty). Backup i restore przed oraz po migracji zgodne. Zapisy w transakcji z `FOR UPDATE` |
| G4 | PASS | Źródła tylko z własnego projektu i snapshotu (I2–I4, `foreign_ref`). Injection oflagowany, URL usunięty (X1). Brak HTML/SVG w schemacie i escapowanie (X2, U6, U18b). Zewnętrzne AI nieużyte (FIXTURE). Dane syntetyczne |
| G5 | PASS | `php -l`, `yarn build`, testy etapu 41 + 28 + 51, pełna regresja 01–09 (29 zestawów) zielona |
| G6 | PASS | ui_stage09 51/51: klawiatura, alert/status, stany kolejki/pusty/błąd/konflikt, 4 szerokości, tekst 200%, kontrast, viewer. 15 screenshotów w `ui-reference/stage09` |
| G7 | PASS | Statusy przebiegu z bazy (kolejka → propozycje), tryb FIXTURE jawny, wynik decyzji per sekcja (role=status), pewność i podstawa przy każdym bloku |
| G8 | PASS | Raport MD i JSON zgodne. UX_TEMPLATE.md (nowy), AI_CONTRACT, DATA_MODEL, TEST_COMMANDS, PROGRESS zaktualizowane |
| G9 | PASS | Etapy 05 i 08 done (silnik AI, snapshot do strategii). Etap 07 z jawnym blockerem live, który nie dotyczy 09. Żadna integracja nie została aktywowana |

## Testy
| Test | Wynik |
|---|---|
| `strategy_ux_integration.php` — UX tylko z małą, niepełną wiedzą (1 fakt, 1 hipoteza, 1 brak); fixture AI z journey, IA i personą; regeneracja po poprawce (diff, odrzucenie, konflikt base); izolacja projektu B | 41/41 PASS |
| `http_strategy_ux.sh` | 28/28 PASS |
| `ui_stage09.mjs` (headless) | 51/51 PASS |
| `yarn build`, `php -l` | OK |
| Pełna regresja 01–09 w tle | 29 zestawów, wszystkie exit 0 |

### Usterki znalezione i naprawione w trakcie etapu
- **Zapis bez zmian tworzył rewizję.** Paginacja nadawała stronom nowe id, a porównanie obejmowało `origin`/`edited`. Teraz id stron są zachowywane według pozycji, a porównanie pomija metadane pochodzenia.
- **Nieaktualny formularz z identyczną treścią dawał „Brak zmian” zamiast 409.** `lock_version` jest teraz sprawdzany przed porównaniem treści.
- **Podwójne „Zastosuj wszystkie” zwracało 409.** Teraz przekierowuje z komunikatem „już zapisane” (idempotentnie).
- **Utracone flagi zagnieżdżonych pól w walidatorze.** Funkcje strzałkowe przechwytywały `$flags` przez wartość; zastąpiono je pętlą.
- **Poziomy scroll przy tekście 200%:**
  - przy 390 px długie słowa w etykietach bloku i w ostrzeżeniu persony — dodano `break-words` w bloku;
  - przy 1280 px kolumna spisu `15rem` zabierała prawie całą szerokość — siatka 1fr/4fr.
- **Podwójny komunikat błędu** na podglądzie propozycji (nagłówek projektu już go pokazuje) — usunięty.

## Migracje
- **Przed:** `backups/local-20261110-1007-pre0008.sql` (704871 B, sha256 `1687a86d4f5aee2b…`, 0600). Restore testowy 36 tabel, sumy zgodne (8218892564).
- **Migracja `0008_strategy`:** nowe tabele `strategy_documents` i `document_revisions`. Drugi przebieg migratora pominął wszystkie migracje.
- **Po:** `backups/local-20261110-1025-post0008.sql` (731255 B, sha256 `82795bec4fee15e5…`, 0600). Restore testowy 38 tabel zgodny (4365581610). Baza `bstorm_restore_test` usunięta.

## Blokery
| Zakres | Powód | Wymagane działanie |
|---|---|---|
| ai_live | AI live nieskonfigurowane; generowanie zweryfikowane wyłącznie w trybie FIXTURE. Nie blokuje etapu (raport działa także ręcznie) | Operator: konfiguracja dostępu, zakresu danych i budżetu (AI_CONTRACT §2), potem `WP bstorm ai contract` i generowanie sekcji live |
| figjam_live | Przeniesiony z etapu 07. Nie dotyczy etapu 09 | Jak w STAGE-07/08 |

## Ryzyka
- **Limit odpowiedzi live.** Domyślne `max_output_tokens = 2000` (16000 znaków) wystarcza na fixture całego raportu, ale odpowiedź live dla 9 sekcji może przekroczyć limit (`oversized_output`). Wtedy generować sekcjami albo podnieść limit w konfiguracji.
- **Plansze bez wymuszonych proporcji.** W podglądzie plansze to karty bez stałego 16:9 — świadomie, żeby nie przycinać treści bez ostrzeżenia. Kontrola przepełnienia plansz i paginacja do PDF to etapy 11–12.
- **Plik `REFERENCE_MAPPING.md`** wskazany w zadaniu nie istnieje w repozytorium ani w załącznikach. Mapowanie sekcji odtworzono w `UX_TEMPLATE.md` i pliku szablonu — do potwierdzenia przez właściciela.
- **Formularz poprawki nie zarządza źródłami bloków** — odwołania są zachowywane. Dodawanie i usuwanie źródeł przyjdzie z edytorem w etapie 11. Nowy ręczny blok tekstowy nie ma źródeł i jest oznaczany jako założenie.
- **Router nie zwraca 405 dla PUT/DELETE** (istniejący wzorzec). Takie żądania niczego nie zmieniają (U27).

## Wznowienie
- **Następny krok:** etap 10 — Generator Marketing Strategy. Może użyć `strategy_documents.type = marketing`, `DocumentService`, `DraftService` i schematu `bstorm.page_block.v1` z własnym szablonem.
- Akceptacja AI live i FigJam live nadal czeka na działanie operatora.
- **Checkpoint:** `.ai-workflow/reports/STAGE-09.json`.
