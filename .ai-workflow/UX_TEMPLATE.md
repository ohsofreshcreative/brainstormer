# UX_TEMPLATE — szablon raportu UX Strategy (etap 09)

Źródło prawdy: `resources/strategy/templates/ux.v1.json` (`id = ux`, `version = 1`, `document_type = ux`, format plansz 16:9).
Dokument zapisuje `template_id` + `template_version`; nowa wersja szablonu = nowy plik `ux.v2.json` i wpis w `Template::CURRENT` — istniejące dokumenty zostają przy swojej wersji.

Mapowanie sekcji wynika z mapowania referencji UX z roadmapy (struktura treści referencyjnego raportu UX, **bez danych klienta**). Treść `REFERENCE_MAPPING.md` (przekazana w etapie 10) potwierdza ten zestaw sekcji UX. Raport marketingowy: `MARKETING_TEMPLATE.md`.

## Sekcje (kolejność stała, każda dokładnie raz)

| # | `key` | Tytuł | Dozwolone bloki | Kategorie wiedzy (zależności, braki) | Uwagi |
|---|---|---|---|---|---|
| 01 | `summary` | Podsumowanie | text, list, card | wszystkie | wnioski tylko z zatwierdzonej wiedzy |
| 02 | `goals` | Cele, metoda i źródła | text, list, table | goals, company | **deterministyczna** (bez AI w r1): metoda, cele z odwołaniami do wpisów, tabela źródeł (snapshot, data, liczba wpisów, SHA-256) |
| 03 | `personas` | Persony i potrzeby | persona, list, card, text | audience, value | persona z hipotez = **proto-persona** |
| 04 | `insights` | Insighty i SWOT | swot, card, list, text, table | swot, competition, positioning | |
| 05 | `journey` | Customer journey | journey, text, list | audience, value | etapy: działania, emocja (słownik), bariery, szanse |
| 06 | `ia` | Architektura informacji | ia, table, list, text | company, value, positioning | drzewo maks. 3 poziomy |
| 07 | `user_flows` | User flows | flow, list, text | audience, company | kroki jako lista |
| 08 | `recommendations` | Rekomendacje i priorytety | recommendation, table, text | wszystkie | każda: uzasadnienie + priorytet + cel pomiaru |
| 09 | `measurement` | Pomiar i kolejne kroki | table, list, text | goals | KPI / metryki |

Okładka (`cover`) — plansza z tytułem i opisem snapshotu, poza listą sekcji.

## Schemat dokumentu `bstorm.page_block.v1`

`resources/strategy/schemas/page_block.v1.json` + `DocumentSchema::validate()` (zestaw sekcji z szablonu, wymagane pola bloków, reguła persony, unikalne id). Ten sam schemat dla edytora plansz (etap 11 — przestawianie sekcji, sekcje własne `custom_…`, plansze z układem; sekcje szablonu tylko ukrywane; `EDITOR_GUIDE.md`) i PDF (etap 12).

- **Dokument**: `schema`, `template {id, version}`, `cover`, `sections[]`.
- **Sekcja**: `key`, `title`, `hidden`, `origin` (template/manual/ai_fixture/ai), `edited`, `snapshot` (uuid), `confidence`, `gaps[] {text, refs, origin}`, `assumptions[]`, `pages[]`, opcjonalnie `run`.
- **Strona (plansza)**: `id`, `type` (cover/section/content), `title`, `layout` (single/two_col/three_col), `blocks[]` (≤6). Paginacja automatyczna (`Blocks::paginate`): otwarcie sekcji + strony treści; bloki duże (persona, swot, journey, ia, table, image) mają własną planszę. Id stron są zachowywane przy zapisie (stabilny hash).
- **Blok**: `id`, `type` (allowlista: text, list, card, table, persona, swot, journey, ia, flow, recommendation, image), `refs[]`, `basis`, `confidence` + pola typu. **Bez HTML/SVG** — diagramy journey/IA/flow to dane renderowane przez kontrolowane partiale.

## Podstawa i pewność (liczone na serwerze, nie przez AI)

| Odwołania bloku | `basis` | `confidence` |
|---|---|---|
| brak | `none` — „Założenie bez źródła” | `none` |
| same fakty | `evidence` | `high` (≥2 fakty) / `medium` |
| fakty + inne | `mixed` | `medium` |
| bez faktów (hipotezy, rekomendacje, braki) | `hypothesis` | `low` |

- Persona deklarowana jako `research`, której źródła nie są w całości faktami → obniżona do `hypothesis` (flaga `persona_downgraded`); ręczny zapis takiej persony → 422 `persona_basis`.
- Pewność sekcji = minimum z bloków. Braki (`gaps`) z wpisów typu „brak” w kategoriach sekcji pochodzą ze snapshotu i trzymają odwołanie do wpisu.

## Przepływ

1. **Utworzenie** (`DocumentService::create`, idempotentne `request_token`): rewizja r1 z szablonu, snapshot przypięty do dokumentu. Raport marketingowy nie jest wymagany.
2. **Generowanie** (`DraftService::request` → silnik etapu 05, kind `ux_strategy` v1): całość albo jedna sekcja, wybrany snapshot projektu. Każda sekcja = osobna propozycja `document_section` (`{doc}:{key}`) z rewizją bazową i `base_section_hash`.
3. **Podgląd** (`/ux/{doc}/generowanie/{run}`): diff względem bieżącej treści, flagi, ostrzeżenie „sekcja zmieniła się od zlecenia”.
4. **Akceptacja** (`DraftService::accept`): blokada wiersza dokumentu, porównanie hasha sekcji; zgodne sekcje → jedna nowa rewizja, niezgodne → `conflict` (nic nie nadpisano). Podwójne kliknięcie → `already`.
5. **Ręczna poprawka** (`/ux/{doc}/sekcje/{key}`, `SectionForm`): `lock_version`; nieaktualny formularz → 409 z porównaniem, treść zachowana; bez zmian → „Brak zmian”.
6. **Zależności i stale**: `knowledge_dependencies` (`target_type = ux_section`) z odwołań bloków i braków, `based_on_revision_id` = rewizja ze snapshotu sekcji. Zatwierdzenie nowej rewizji wpisu → `stale_marks` tylko dla zależnych sekcji; akceptacja treści z nowszego snapshotu zamyka znaczniki; „Oznacz jako przejrzane” — bez zmiany treści.
7. **Historia**: rewizje niemutowalne (`content` + SHA-256, weryfikacja `intact`).
