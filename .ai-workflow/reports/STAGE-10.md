# STAGE-10 — Generator Marketing Strategy

Status raportu: **done** (zakres lokalny).
- live: **not_verified**. AI jest nieskonfigurowane (`not_configured`), więc generowanie działa w trybie FIXTURE. FigJam ma blocker z etapu 07, który nie dotyczy tego etapu.
- Data: 2026-11-10.

Środowisko:
- LocalWP `http://brainstormer.local/brainstormer/`, MySQL 8.4.0, PHP 8.5;
- git `513488a` (zmiany niezacommitowane);
- testy przeglądarkowe wyłącznie w chrome-headless-shell (Playwright cache 1254).

## Wynik
Raport **Marketing Strategy** powstaje samodzielnie z tego samego wspólnego snapshotu wiedzy co UX. Raport UX nie jest potrzebny. Kontrakt szablonu i bloków: `.ai-workflow/MARKETING_TEMPLATE.md`.

- **Szablon `marketing@1`** (`resources/strategy/templates/marketing.v1.json`) zgodny z `REFERENCE_MAPPING.md`. Dwanaście sekcji:
  - podsumowanie;
  - cele i baseline;
  - rynek, konkurencja i SWOT;
  - segmentacja i targeting;
  - pozycjonowanie i wartość;
  - komunikacja;
  - kanały i content;
  - lejek TOFU/MOFU/BOFU;
  - kampanie;
  - scenariusze budżetu;
  - harmonogram;
  - KPI i pomiar.

  Sekcje można ukryć. Dodawanie i przestawianie sekcji przyjdzie z edytorem plansz w etapie 11.
- **Ten sam silnik i schemat co w etapie 09.** `DocumentService`, `DraftService`, `StrategyController` i widoki zostały uogólnione na typ dokumentu (`ux` / `marketing`). Schemat to `bstorm.page_block.v1`, rozszerzony addytywnie o nowe bloki. **Bez nowej migracji.**
  - Trasy: `/brainstormer/marketing` (wybór projektu) i `/projekty/{p}/marketing/…`.
  - Zakładka „Marketing Strategy” w projekcie; moduł w nawigacji jest już dostępny, a nie „planowany”.
  - Dokument innego typu pod adresem typu → 404.
- **Nowe bloki** z regułami po stronie serwera:
  - `kpi`: jednostka, okres, cel i założenie. Baseline tylko z faktem kategorii „Cele i KPI”; brak baseline = `null`, czyli „brak danych”, a nie 0. Wartość rzeczywista tylko ręcznie i z opisem źródła pomiaru.
  - `budget`: waluta (PLN/EUR/USD), okres i scenariusze z kwotą i założeniami. Opisany jako prognoza, nie gwarancja.
  - `funnel`: TOFU/MOFU/BOFU.
  - `campaign`: oznaczona jako „nie jest uruchamiana w systemach reklamowych”.
  - `channel`.
- **Fakty a propozycje.** Plany, KPI, budżety, kampanie i kanały oraz każdy blok bez podstawy w faktach mają etykietę „Propozycja strategii (moduł)”. Treść oparta wyłącznie na faktach ma etykietę „Baza wiedzy”. Podstawa i pewność są przy każdym bloku.
- **Generator `marketing_strategy` v1** (prompt + schemat) obsługuje całość albo jedną sekcję przez silnik etapu 05 i daje podgląd z diffem oraz akceptację. W odpowiedzi AI:
  - wartości rzeczywiste KPI są usuwane (`actual_removed`);
  - baseline bez faktu → `null` (`baseline_unverified`).
- **Sekcja „Cele i baseline” w r1 jest deterministyczna:**
  - metoda i cele z odwołaniami;
  - zasada baseline;
  - tabela źródeł snapshotu;
  - luka „Brak baseline”, gdy snapshot nie ma faktów o celach.
- **Ręczny formularz** dla bloków marketingowych:
  - KPI w liniach „metryka | jednostka | okres | baseline | cel | założenie | wynik | źródło”;
  - budżet: waluta i okres jako listy wyboru, scenariusze w liniach;
  - lejek, kampania i kanał jako pola.
- **Zależności i nieaktualność** (`marketing_section`):
  - zmiana wspólnej wiedzy oznacza jako nieaktualne zależne sekcje obu raportów i nie zmienia ich treści;
  - regeneracja zlecona przed ręczną poprawką kończy się konfliktem, a poprawka zostaje.
- **Brak połączeń zewnętrznych.** Moduł nie łączy się z systemami reklamowymi ani analitycznymi: w teście integracyjnym było 0 żądań HTTP, a kod nie zawiera wywołań HTTP ani API reklamowych.

## Kryteria
| ID | Status | Dowód |
|---|---|---|
| C1 | PASS | Marketing bez raportu UX (M1, HTTP H2/H5, UI M2–M3). Wspólne fakty z tego samego snapshotu: UX i marketing zależą od tej samej rewizji faktu (C1). Baseline z faktu z odwołaniem (C2). Zmiana wiedzy → stale w obu raportach (C4) |
| C2 | PASS | Kanały, lejek, kampanie, KPI i budżety to propozycje z założeniami (G3–G5, UI M9–M11). Edytowalne w formularzu (K4, B3, H17). Propozycja bez założeń → 422 (B2, B5). Budżet z jednostkami, walutą i okresem (G3, B1, B3, H11, H18–H20) |
| C3 | PASS | Brak baseline jawny jako „brak danych”, nie 0 (M2, G2, H6, UI M4). Ręczny baseline bez faktu → 422 (K2, H16). „Wynik” od AI usunięty (G2). Wartość rzeczywista tylko ze źródłem pomiaru (K1, K4, H15, H17). Cel opisany jako prognoza |
| G1 | PASS | Zmiany tylko w motywie Brainstormer. Bez commitów, pushu, deployu i aktywacji integracji. Nie dotykano HUNTER, Guesstimate, Fill Me In, Christie ani źródeł referencji |
| G2 | PASS | Nonce na POST (H3). Viewer: 403 w serwisach i HTTP (M3, I4, H9); w UI tylko odczyt (H21, V1). IDOR i typ w adresie → 404 (H7, H23, I1–I2). Bez dostępu → 403/404 (H24) |
| G3 | PASS | Bez migracji (kolumny `type` i tabele zależności są generyczne), więc backup ani restore nie były wymagane. Zapisy jak w 09: w transakcji z `FOR UPDATE` i `lock_version` |
| G4 | PASS | Źródła tylko z własnego projektu i snapshotu (I2–I3). Injection oflagowany, URL usunięty (I5). 0 połączeń zewnętrznych (X1–X2). Escapowanie i brak HTML w treści (G6). Dane syntetyczne |
| G5 | PASS | `php -l`, `yarn build`. Testy etapu: 36 + 24 + 57. Regresja etapu 09: 41 + 28 + 51. Pełna regresja 01–10: 32 zestawy, wszystkie exit 0 |
| G6 | PASS | ui_stage10 57/57: klawiatura, alert z odnośnikiem do bloku, stany kolejki/pusty/błąd, 4 szerokości, tekst 200%, kontrast, viewer. Screenshoty w `ui-reference/stage10` |
| G7 | PASS | Statusy przebiegu z bazy, tryb FIXTURE jawny, wynik decyzji (role=status), podstawa, pewność i rozróżnienie baza/propozycja przy każdym bloku |
| G8 | PASS | Raport MD i JSON zgodne. Nowy MARKETING_TEMPLATE.md. Zaktualizowane: AI_CONTRACT, DATA_MODEL, UX_TEMPLATE, TEST_COMMANDS, PROGRESS |
| G9 | PASS | Etapy 05, 08 i 09 done (silnik AI, snapshot do strategii, schemat dokumentu). Etap 07 ma jawny blocker live, który nie dotyczy 10. Żadna integracja nie została aktywowana |

## Testy
| Test | Wynik |
|---|---|
| `marketing_integration.php`: marketing bez UX z częściową wiedzą bez baseline; budżet z jednostkami, walutą i okresem; KPI cel vs wynik; brak połączeń zewnętrznych; regeneracja sekcji i zmiana wiedzy bez nadpisania ręcznych poprawek; wspólny snapshot UX + marketing; izolacja | 36/36 PASS |
| `http_marketing.sh` | 24/24 PASS |
| `ui_stage10.mjs` (headless) | 57/57 PASS |
| Regresja etapu 09: `strategy_ux_integration.php`, `http_strategy_ux.sh`, `ui_stage09.mjs` | 41/41, 28/28, 51/51 PASS |
| `yarn build`, `php -l` | OK |
| Pełna regresja 01–10 w tle | 32 zestawy (lint + 01–10), wszystkie exit 0 |

### Usterki znalezione i naprawione w trakcie etapu
- **Utrata tekstu z „ą” w formularzu poprawki** — usterka z etapu 09. `preg_split('/\R/')` bez flagi `u` dzielił tekst na bajcie 0x85 (drugi bajt „ą” w UTF-8), więc znikało słowo przed „ą”, np. „Klienci szukają …” → „dostawcy …”. Naprawiono flagą `/u` i dodano test regresji (B4).
- **„Brak zmian” zależny od kolejności pól.** Hash sekcji porównywał JSON z kolejnością kluczy, a AI i formularz podają pola w innej kolejności. Hash jest teraz kanoniczny (posortowane klucze obiektów).
- **Poziomy scroll przy tekście 200% (1280 px).** Dwukolumnowa lista pól kampanii i kanału w wąskiej planszy przepełniała się. Teraz pola są ułożone pionowo.

## Migracje
Brak. `strategy_documents.type` (VARCHAR 20) i `knowledge_dependencies.target_type` / `document_type` są generyczne od 0008/0003. Backup i restore nie były wymagane (bez zmian schematu bazy).

## Blokery
| Zakres | Powód | Wymagane działanie |
|---|---|---|
| ai_live | AI live nieskonfigurowane; generowanie zweryfikowane wyłącznie w FIXTURE. Nie blokuje etapu (raport działa także ręcznie) | Operator: konfiguracja dostępu, zakresu danych i budżetu (AI_CONTRACT §2), potem `WP bstorm ai contract` |
| ads_integration | Wyniki kampanii (Ads/analityka) nie są pobierane — brak uzgodnionej integracji (zgodnie z zakresem etapu) | Decyzja właściciela i osobny etap integracji; do tego czasu wyniki tylko ręcznie ze źródłem |
| figjam_live | Przeniesiony z etapu 07; nie dotyczy etapu 10 | Jak w STAGE-07/08 |

## Ryzyka
- **Limit odpowiedzi live.** Dwanaście sekcji z blokami KPI i budżetu może przekroczyć domyślne `max_output_tokens = 2000`. Wtedy generować sekcjami albo podnieść limit.
- **Formularz w liniach z separatorem `|`** (KPI, scenariusze budżetu) jest prosty, ale podatny na pomyłki. Edytor plansz (etap 11) powinien dać pola strukturalne. Błędy są wykrywane (422 z odnośnikiem do bloku).
- **Baseline a znaczenie faktu.** Serwer sprawdza, że baseline wskazuje fakt kategorii „Cele i KPI”, ale nie sprawdza, czy liczba w fakcie zgadza się z baseline. Odwołanie jest widoczne przy bloku i wymaga przeglądu człowieka.
- **Ręczny baseline** jest możliwy tylko przy istniejącym odwołaniu do faktu (ta sama metryka). Dodawanie źródeł przyjdzie w edytorze w etapie 11.
- **Kanoniczny hash sekcji.** Propozycje zlecone przed tą zmianą mogą przy akceptacji dać fałszywy `conflict`. Dotyczy wyłącznie danych testowych, bo raportów produkcyjnych jeszcze nie ma.

## Wznowienie
- **Następny krok:** etap 11 — Edytor plansz, autosave i historia. Wejście: dokumenty `ux` i `marketing` w `bstorm.page_block.v1` z blokami z allowlisty.
- AI live, FigJam live i ewentualna integracja wyników kampanii czekają na decyzję operatora.
- **Checkpoint:** `.ai-workflow/reports/STAGE-10.json`.
