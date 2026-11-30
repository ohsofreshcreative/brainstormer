# MARKETING_TEMPLATE — szablon raportu Marketing Strategy (etap 10)

Źródło prawdy: `resources/strategy/templates/marketing.v1.json`. Szablon ma `id = marketing`, `version = 1`, `document_type = marketing`, a plansze mają format 16:9.

Dokument zapisuje `template_id` i `template_version`. Nowa wersja szablonu to nowy plik `marketing.v2.json` i wpis w `Template::CURRENT`. Istniejące dokumenty zostają przy swojej wersji.

Mapowanie sekcji pochodzi z `REFERENCE_MAPPING.md` (szablon marketing). Przeniesiono strukturę treści referencyjnej strategii, **bez danych klienta**.

Raport marketingowy jest **niezależny od raportu UX**:
- powstaje z tego samego wspólnego snapshotu wiedzy i nie wymaga dokumentu UX;
- fakty pochodzą wyłącznie z bazy wiedzy;
- kanały, kampanie, KPI i budżety są propozycjami modułu.

## Sekcje (kolejność stała, każda dokładnie raz)

| # | `key` | Tytuł | Dozwolone bloki | Kategorie wiedzy | Uwagi |
|---|---|---|---|---|---|
| 01 | `summary` | Podsumowanie | text, list, card | wszystkie | wnioski: fakty oddzielone od propozycji |
| 02 | `goals` | Cele i baseline | text, list, table, kpi | goals, company | **deterministyczna** w r1 (szczegóły pod tabelą) |
| 03 | `market` | Rynek, konkurencja i SWOT | swot, card, list, text, table | competition, swot, company | konsekwencje zatwierdzonej bazy SWOT |
| 04 | `segmentation` | Segmentacja i targeting | card, list, table, text | audience | |
| 05 | `positioning` | Pozycjonowanie i propozycja wartości | card, text, list | positioning, value | |
| 06 | `communication` | Komunikacja | card, list, text, table | value, positioning, audience | komunikaty, dowody, ton |
| 07 | `channels` | Kanały i content | channel, table, list, text | audience, company | kanał z rolą i założeniami |
| 08 | `funnel` | Lejek TOFU / MOFU / BOFU | funnel, text, list | audience, goals | cel, kanały, treści i mierniki per etap |
| 09 | `campaigns` | Kampanie | campaign, text, list | goals, audience, value | propozycje, **bez uruchamiania w systemach reklamowych** |
| 10 | `budget` | Scenariusze budżetu | budget, table, text | company, goals | waluta, okres, założenia; prognoza, nie gwarancja |
| 11 | `schedule` | Harmonogram | table, list, text | company, goals | okres, działanie, kanał |
| 12 | `kpi` | KPI i pomiar | kpi, table, text, list | goals | cel vs wartość rzeczywista |

Sekcja `goals` w r1 zawiera:
- metodę i cele z odwołaniami;
- zasadę baseline;
- tabelę źródeł snapshotu.

Gdy snapshot nie ma faktów kategorii `goals`, sekcja dostaje lukę „Brak baseline”.

Sekcje można ukryć w formularzu poprawki („Ukryj sekcję w raporcie”). Od etapu 11 edytor plansz (`EDITOR_GUIDE.md`) pozwala przestawiać sekcje, dodawać sekcje własne (`custom_…`) i plansze; sekcji szablonu nie można usunąć, tylko ukryć.

## Bloki marketingowe (schemat `bstorm.page_block.v1`, rozszerzenie addytywne)

| Blok | Pola wymagane | Reguły (serwer, nie AI) |
|---|---|---|
| `kpi` | `kpis[]`: `metric`, `unit`, `period`, `target` (liczba), `assumption`; `baseline` = liczba albo `null` | Baseline wymaga `baseline_ref` z faktem kategorii `goals`. Brak baseline to `null` („brak danych”), nigdy 0. Wartość rzeczywista (`actual`) wymaga `actual_source` i jest wpisywana **tylko ręcznie**, a AI jej nie dostarcza |
| `budget` | `currency` (PLN / EUR / USD), `period`, `scenarios[]`: `name`, `amount` > 0, `assumptions[]` (≥ 1), opcjonalnie `items[]` (`label`, `amount`) | Pozycje ponad kwotę scenariusza dostają flagę `budget_items_exceed`. Opis „prognoza, nie gwarancja wyniku” |
| `funnel` | `funnel.tofu / mofu / bofu`: `goal`, `channels[]`, `content[]`, `kpis[]` | Każdy etap musi mieć cel |
| `campaign` | `title`, `objective`, `channels[]`, `timing`, `assumptions[]`; opcjonalnie `audience`, `message` | Opis „nie jest uruchamiana w systemach reklamowych” |
| `channel` | `title`, `role`, `assumptions[]`; opcjonalnie `content[]`, `cadence` | |

Okresy: `month` (miesięcznie), `quarter` (kwartalnie), `year` (rocznie), `campaign` (na czas kampanii).

Liczby są zapisywane jako liczby JSON. Formularz przyjmuje zapis polski („12 500,50”), a pusta albo niepoprawna liczba to `null`.

**Baza wiedzy a propozycja modułu.** Bloki `kpi`, `budget`, `funnel`, `campaign`, `channel` i `recommendation` oraz każdy blok, którego podstawa nie jest `evidence`, są oznaczane jako **„Propozycja strategii (moduł)”**. Pozostałe bloki są oznaczane jako **„Baza wiedzy”** (`Blocks::isProposal`). Podstawa i pewność są liczone jak w UX (`UX_TEMPLATE.md`).

## Generator `marketing_strategy` v1

Generator ma prompt `resources/ai/prompts/marketing_strategy.v1.txt` i schemat `resources/ai/schemas/marketing_strategy.v1.json`.

- **Wywołanie.** Zlecany wyłącznie z dokumentu (`params.document`), dla całości albo jednej sekcji, przez silnik etapu 05. Nie ma go na liście rodzajów w zakładce Propozycje AI. Generator innego typu dla tego dokumentu zwraca `document_invalid` (404).
- **Walidacja** (`OutputValidator::strategy`) działa tak jak dla UX:
  - odrzuca: `wrong_section`, `block_not_allowed`, `foreign_ref`, `block_incomplete`, `section_empty`;
  - flaguje: `block_without_source` i `possible_injection`, a adresy URL są usuwane.
- **KPI w odpowiedzi AI.** `actual` jest usuwane (flaga `actual_removed`). Baseline bez faktu `goals` jest zamieniany na `null` (flaga `baseline_unverified`).
- **Brak połączeń zewnętrznych.** Moduł nie łączy się z systemami reklamowymi ani analitycznymi. Wyniki kampanii można tylko wpisać ręcznie z opisem źródła. Integracja wymaga osobnej, uzgodnionej decyzji.

## Przepływ i ochrona ręcznych poprawek

Przepływ jest identyczny jak w `UX_TEMPLATE.md` (`DocumentService` / `DraftService` z parametrem typu):

1. **Utworzenie:** `/projekty/{p}/marketing` (idempotentny `request_token`).
2. **Generowanie** dla całości albo sekcji.
3. **Podgląd** z diffem.
4. **Akceptacja:** pojedyncza albo zbiorcza, w jednej rewizji.
5. **Ręczna poprawka:** `/marketing/{doc}/sekcje/{key}` z `lock_version`.
6. **Historia.**

Ochrona ręcznych poprawek:
- Propozycja zlecona przed ręczną poprawką → `conflict` przy akceptacji, nic nie zostaje nadpisane.
- Zmiana wspólnej wiedzy → `stale_marks` tylko w zależnych sekcjach (`target_type = marketing_section`), bez zmiany treści.

Raport UX pod `/marketing/…` i raport marketingowy pod `/ux/…` zwracają 404.
