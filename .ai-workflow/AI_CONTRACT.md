# AI_CONTRACT (etap 05 — silnik generowania AI)

AI w Brainstormerze **tylko proponuje**. Każdy wynik jest propozycją (`generation_proposals`) z wersją wejścia, promptu i schematu, źródłami oraz jawnym trybem. Zmianę w danych projektu wprowadza wyłącznie akceptacja człowieka, po sprawdzeniu wersji bazowej. Nic nie jest zatwierdzane ani publikowane automatycznie.

Kod: `app/Brainstormer/Ai/*`, joby: `app/Brainstormer/Jobs/*`, UI: `resources/views/brainstormer/ai/*`, prompty: `resources/ai/prompts/*.v1.txt`, schematy: `resources/ai/schemas/*.v1.json`.

## 1. Tryby i stany
| Tryb (`BSTORM_AI_MODE`) | Stan | Zachowanie |
|---|---|---|
| `off` | `off` | Generowanie wyłączone (domyślne poza środowiskiem local/development). |
| `fixture` | `fixture` | Deterministyczne odpowiedzi syntetyczne (`FixtureProvider`). Każdy przebieg i propozycja ma znacznik **FIXTURE**. To nie jest wynik modelu. Domyślne lokalnie. |
| `live` + niepełna konfiguracja | `unconfigured` | Zlecenie zwraca 409 `ai_unconfigured`. UI pokazuje listę braków i zablokowany przycisk z wyjaśnieniem. **Nigdy nie ma udawanego wyniku live.** |
| `live` + pełna konfiguracja | `live` | `HttpProvider`, tylko po decyzji właściciela (zakres danych i budżet). |

Lokalny przełącznik do testów UI: opcja `bstorm_ai_mode_override`, ustawiana tylko z WP-CLI i ignorowana poza `local`/`development`. Test UI usuwa ją po zakończeniu.

## 2. Konfiguracja (tylko serwer: stałe `wp-config.php` lub zmienne środowiskowe; filtr `bstorm_ai_config`)
| Stała | Znaczenie |
|---|---|
| `BSTORM_AI_FORMAT` | `anthropic_messages` albo `openai_chat`. Dostawca nie jest wybrany na stałe. |
| `BSTORM_AI_ENDPOINT` | wyłącznie `https://`, bez przekierowań (`redirection=0`, `sslverify=true`) |
| `BSTORM_AI_API_KEY` | sekret; nigdy w repo, bazie, logach, odpowiedziach HTTP ani w przeglądarce |
| `BSTORM_AI_MODEL` | identyfikator modelu |
| `BSTORM_AI_PRICE_IN_PER_MTOK` / `_OUT_PER_MTOK` | cena w USD za 1 mln tokenów (do kosztu i budżetu) |
| `BSTORM_AI_DAILY_BUDGET_USD` / `BSTORM_AI_PROJECT_DAILY_BUDGET_USD` | dzienny limit globalny i per projekt (doba UTC) |
| `BSTORM_AI_DATA_SCOPE_ACK` | `true` = właściciel zaakceptował zakres danych i politykę dostawcy |

Limity domyślne:
- kontekst: 12 000 tokenów (szacunek: znaki / 4);
- odpowiedź: 2 000 tokenów; surowa odpowiedź do 16 000 znaków;
- timeout: 45 s;
- 3 próby;
- 3 aktywne przebiegi na projekt.

`wp bstorm ai status` pokazuje tryb, stan, braki i obecność klucza (tak/nie), nigdy jego wartość.

### 2a. Konfiguracja z Ustawień aplikacji (decyzja właściciela, 2026-11-10)
Administrator (`bstorm_manage_projects`) może ustawić te same pola w **Ustawienia → Integracja AI**: tryb, dostawcę (Anthropic / OpenAI / inny zgodny z OpenAI), model, ceny, budżety, akceptację zakresu danych i klucz API.
- Pierwszeństwo: stała `wp-config.php` → zmienna środowiskowa → zapis z Ustawień → domyślne. Pola nadpisane na serwerze są w UI tylko do odczytu.
- Klucz zapisywany w opcji `bstorm_ai_settings` **zaszyfrowany** (libsodium secretbox, klucz z `wp_salt('auth')` — sole w `wp-config.php`, nie w bazie). Pole tylko do zapisu: wartość nie wraca do HTML/JSON/logów; UI pokazuje „ustawiony · …ostatnie 4 znaki”. Zmiana soli unieważnia zapis (komunikat „wklej ponownie”).
- Adres API tylko `https://`, bez localhost/`.local` i adresów prywatnych/zarezerwowanych. Zapis wymaga nonce; log aktywności zawiera wyłącznie nazwy zmienionych pól.
- Budżety dzienne są opcjonalne: 0 / puste = bez limitu (decyzja właściciela, 2026-11-10); koszt nadal liczony z cen i widoczny w Ustawieniach.
- Zmiana względem pierwotnej zasady „klucz nigdy w bazie”: kopia bazy zawiera szyfrogram, ale bez soli z `wp-config.php` nie da się go odczytać.

### 2b. Pytania Discovery do sekcji (2026-11-10)
Generator `discovery_plan` dodaje pytania od razu do sekcji warsztatu (bez osobnego przeglądu propozycji) — to robocza lista, którą człowiek edytuje i zatwierdza przyciskiem „Eksportuj do FigJam”. AI nie zatwierdza zestawu ani niczego nie wysyła. Domyślne limity wywołania: `max_output_tokens` 16 000 (modele z myśleniem wliczają je do wyjścia), `timeout` 180 s.

## 3. Prompty i schematy (wersjonowane)
| Generator (`kind`) | Prompt / schemat | Cel propozycji | Zastosowanie |
|---|---|---|---|
| `knowledge_synthesis` | `knowledge_synthesis.v1` | nowy wpis wiedzy / nowa rewizja istniejącego | **etap 05** — rewizja „do przeglądu” przez `KnowledgeService` (`origin = ai` lub `ai_fixture`) |
| `discovery_questions` | `discovery_questions.v1` | pytanie Discovery | etap 06 (teraz tylko odrzucenie; akcja zastosowania `aria-disabled` z wyjaśnieniem) |
| `section_ux` | `section_ux.v1` | sekcja raportu UX (bloki z allowlisty) — generator z zakładki Propozycje AI, tylko podgląd/odrzucenie (zastępuje go `ux_strategy`) | — |
| `marketing_strategy` | `marketing_strategy.v1` | sekcje dokumentu Marketing Strategy (`document_section`, jak `ux_strategy`) | **etap 10** — wyłącznie z dokumentu marketingowego; KPI bez wartości rzeczywistych od AI (`actual_removed`), baseline tylko z faktem `goals` (`baseline_unverified` → null); budżet z walutą, okresem i założeniami; bez połączeń z systemami reklamowymi. Szczegóły: `MARKETING_TEMPLATE.md` |
| `ux_strategy` | `ux_strategy.v1` | sekcje dokumentu UX (`document_section`, `{doc}:{key}`; base = rewizja dokumentu + `base_section_hash`) | **etap 09** — wyłącznie z dokumentu (`params.document`), całość lub sekcja; akceptacja w dokumencie (`DraftService`), nie w zakładce AI; ukryty na liście rodzajów AI |
| `page_edit` | `page_edit.v1` | jedna plansza dokumentu UX lub marketingowego (`document_page`, `{doc}:{page}`; base = rewizja dokumentu + `base_page_hash` z tytułu, układu i bloków) | **etap 11** — wyłącznie z edytora plansz (`/edytor/ai`), akcje `expand` (Rozbuduj) / `shorten` (Skróć) / `alternative` (Alternatywa) / `discovery` (Generuj z Discovery: kontekst z odpowiedzi Discovery `D…`, bez nich 422 `discovery_empty`); bloki z allowlisty sekcji szablonu bez `image`; wynik zawsze propozycja z diffem — akceptacja sprawdza hash planszy (ręczna zmiana → `conflict`) i lock edytora (409); nowe ID bloków; ukryty na liście rodzajów AI. Szczegóły: `EDITOR_GUIDE.md` |
| `section_marketing` | `section_marketing.v1` | sekcja raportu marketingowego | etap 10 |

- Każdy przebieg zapisuje:
  - `prompt_id`;
  - `prompt_version`;
  - `prompt_hash` (SHA-256 promptu systemowego, zadania i schematu);
  - `schema_version`;
  - `input_hash` (SHA-256 kontekstu);
  - `snapshot_id`.
- Zmiana pliku promptu po zleceniu → job kończy się błędem `prompt_changed` (bez wywołania dostawcy).
- Allowlista bloków sekcji: `text`, `list`, `card`, `table`, `persona`, `swot`, `journey`, `ia` (`ux_strategy`: także `flow`, `recommendation`; dozwolone bloki per sekcja z szablonu — inaczej `block_not_allowed`).
- `page_edit` (`OutputValidator::page`): ta sama walidacja bloku co sekcje (`strategyBlock`); odwołania `knowledge:` ze snapshotu i `answer:` z odpowiedzi Discovery w kontekście; model nie dostaje ID, basis ani układu planszy, a wartości rzeczywiste KPI są wycięte.
- `ux_strategy` i `marketing_strategy` (`OutputValidator::strategy`, szablon wg typu dokumentu): odrzuca sekcję spoza zakresu (`wrong_section`), blok niedozwolony/niekompletny, odwołanie spoza snapshotu (`foreign_ref`), pustą sekcję; `basis`/`confidence` liczy serwer z typów odwołań, persona „research” bez samych faktów → hipoteza (`persona_downgraded`), blok bez źródeł → `block_without_source`. Szczegóły: `UX_TEMPLATE.md`. Pola spoza allowlisty są odrzucane (`additionalProperties: false`).

## 4. Kontekst (`ContextBuilder`)
- **Tylko:**
  - brief projektu;
  - zatwierdzone rewizje z wybranego snapshotu (`K1…`);
  - fragmenty bieżących wersji materiałów (`S1…`), które mają `ai_allowed = 1` (zgoda nadawana ręcznie na stronie materiału, domyślnie brak), status `active` i są sparsowane (`parsed` / `partial`);
  - żądana sekcja.
- Snapshot z innego projektu → `snapshot_invalid`. Sekcja spoza listy → `section_invalid`. Sekcja raportu bez snapshotu → `snapshot_required`.
- Lokalne identyfikatory (K1, S1) są mapowane na tokeny źródeł wyłącznie po stronie serwera. Model nie widzi UUID ani ID bazy.
- Treść materiałów to **dane, nie instrukcje**:
  - jest neutralizowana (`<` → ‹, `>` → ›) i ujęta w ograniczniki;
  - prompt systemowy zakazuje wykonywania poleceń z materiałów.
- Przekroczenie limitu:
  - fragmenty są pomijane od końca (`omitted` w metadanych);
  - gdy nie mieści się nawet brief i wiedza → 422 `context_too_large`;
  - pusty kontekst → `context_empty`.

## 5. Walidacja wyniku (`OutputValidator`) — przed zapisem czegokolwiek
1. Rozmiar surowej odpowiedzi ≤ limit, inaczej `output_too_large`.
2. JSON (dopuszczalny blok ```json), inaczej `invalid_json`.
3. Zgodność ze schematem, inaczej `schema_invalid`.
4. Każdy `source_refs` musi być lokalnym ID z tego kontekstu. Nieznane albo cudze ID (np. `S999`, source_id innego projektu) **odrzuca element**. Brak poprawnych elementów → `no_valid_items`.
5. Fakt bez źródła → degradacja do hipotezy (flaga `downgraded_no_evidence`).
6. Treść przypominająca polecenie (prompt injection) → flaga `possible_injection` i ostrzeżenie „Podejrzana treść” w UI. Nic nie jest wykonywane.
7. URL-e są usuwane (`[adres usunięty]`, flaga `url_removed`).

Odrzucony przebieg nie zapisuje żadnej propozycji. Widok przebiegu pokazuje stan błędu i akcję ponowienia.

## 6. Joby (`ai_generate`)
- **Idempotencja żądania:**
  - formularz niesie `request_token` (UUID);
  - `request_key = sha256(projekt | token)` z `UNIQUE (project_id, request_key)`;
  - powtórzony POST zwraca ten sam przebieg. Klucz joba: `ai:{uuid przebiegu}`, więc jest jeden job.
- **Retry:**
  - błędy retryable to timeout (cURL 28), 408/5xx i 429;
  - backoff 30 s × 2^(próba−1); przy 429 brany jest `Retry-After`, nie krótszy niż backoff;
  - 401/403 i 4xx nie są ponawiane;
  - po wyczerpaniu prób stan to `failed` z ogólnym komunikatem (bez treści błędu dostawcy).
- **Anulowanie i ponowienie:**
  - anulowanie zakolejkowanego lub trwającego joba; wynik, który nadejdzie po anulowaniu, nie jest zapisywany;
  - ponowienie (`retry`) używa tego samego przebiegu i tego samego joba.
- **Checkpoint:**
  - surowa odpowiedź (`checkpoint_response`) zapisywana jest przed walidacją;
  - po crashu workera `recoverOrphans` przywraca job, a handler kończy przetwarzanie z checkpointu **bez ponownego wywołania dostawcy** (bez drugiego kosztu).
- **Budżet:**
  - przed każdym wywołaniem live następuje rezerwacja (`Budget::reserve`) na podstawie `ai_calls` (µUSD, doba UTC, globalnie i per projekt);
  - wyczerpany budżet → `budget_exhausted` bez wywołania dostawcy.

## 7. Logi (`ai_calls`, prywatne metadane)
- Zapisywane pola:
  - projekt, przebieg, job, próba, tryb, dostawca, model;
  - prompt i wersja;
  - wynik (`ok` / `timeout` / `rate_limited` / …), status HTTP;
  - tokeny, koszt, latencja.
- **Bez** treści promptu, odpowiedzi, klucza i nagłówków.
- Test H9 sprawdza, że sekret nie występuje w żadnej tabeli.

## 8. Propozycje i akceptacja (`ProposalService`)
- Statusy: `pending` → `accepted` | `rejected` | `conflict`.
- Każda propozycja przechowuje:
  - `payload` (dane zwalidowane wg schematu);
  - `refs` (zweryfikowane tokeny źródeł);
  - `evidence` (`sourced` / `none`);
  - `flags`;
  - `mode`;
  - `base_revision_id` (bieżąca rewizja celu w chwili generowania albo „nowy element”).
- **Akceptacja** (z opcjonalną poprawką tytułu i treści przez człowieka):
  - w transakcji z blokadą wiersza sprawdza, że bieżąca rewizja celu == `base_revision_id`. Gdy się różni → 409 `proposal_stale`, status `conflict`, **nic nie zostaje nadpisane**;
  - ponownie weryfikuje źródła w projekcie;
  - tworzy rewizję **do przeglądu** przez `KnowledgeService` (nie zatwierdza jej).
- Ponowna decyzja → 409 `proposal_decided`. Typ bez dostępnej ścieżki zastosowania → 409 `apply_unavailable`.
- Widok propozycji pokazuje:
  - tryb (FIXTURE / LIVE);
  - pochodzenie (prompt, schemat, hash wejścia, rewizja bazowa, model);
  - źródła z cytatem i lokalizacją;
  - flagi;
  - diff względem bazy;
  - ostrzeżenie o nieaktualnej bazie przed akcją.

## 9. Dostęp
- Odczyt: członkowie projektu (viewer: tylko odczyt, bez formularzy i akcji).
- Zlecanie, anulowanie i decyzje: owner/editor (`edit_project`).
- Nie-członek → 404. Przebieg lub propozycja innego projektu przez URL → 404. Wszystkie POST-y wymagają nonce. Projekt zarchiwizowany → 409.

## 10. Kontrakt live (osobny test)
`wp bstorm ai contract`:
- tryb inny niż live lub brak konfiguracji → **NOT_RUN**, exit 2, z listą braków (bez wartości);
- pełna konfiguracja → jedno minimalne wywołanie (≤ 64 tokeny odpowiedzi) na treści syntetycznej, po sprawdzeniu budżetu (`Budget::reserve`). PASS, gdy odpowiedź to JSON `{"ok": true}`. Wypisuje tylko status HTTP, tokeny i latencję.

Uruchamiać dopiero po decyzji właściciela (zakres danych, polityka dostawcy, budżet). Domyślnie żadne materiały klienta (w tym PDF Vakpol) nie są wysyłane do zewnętrznego modelu.
