# STAGE-05 — Silnik generowania AI

- Status: **done** (zakres: lokalnie, tryb fixture)
- Integracje live: **AI nieskonfigurowane** (kontrakt live NOT_RUN — czeka na decyzję właściciela), FigJam niezweryfikowany, API Christie niedostępne
- Data: 2026-11-10 · commit bazowy `513488a`, zmiany niezacommitowane · deploy: nie

## Wynik
**Zasada: AI tylko proponuje**
- Każdy wynik to propozycja z danymi pochodzenia:
  - schemat i wersja wejścia (snapshot, hash wejścia);
  - wersja i hash promptu;
  - zweryfikowane źródła z cytatem;
  - jawny tryb **FIXTURE** / LIVE.
- Akceptacja ponownie sprawdza `base_revision`. Gdy baza się zmieniła → 409, propozycja przechodzi w konflikt, a ręczna zmiana zostaje nienadpisana.
- Zaakceptowana propozycja wiedzy staje się rewizją **do przeglądu** (`origin = ai` / `ai_fixture`). Nie jest zatwierdzana automatycznie.

**Silnik**
- Adapter dostawcy (`Provider`):
  - `HttpProvider` (formaty `anthropic_messages` i `openai_chat`, tylko https, bez przekierowań);
  - `FixtureProvider` z 11 deterministycznymi scenariuszami.
- Dostawca i model są konfigurowane wyłącznie po stronie serwera; nie wybrano konkretnego dostawcy.
- Brak pełnej konfiguracji live daje stan `unconfigured` (409, lista braków, zablokowane zlecenie). Nigdy nie powstaje udawany wynik live.
- 4 generatory z wersjonowanymi promptami i schematami JSON (`resources/ai`):
  - synteza wiedzy (zastosowanie w tym etapie);
  - pytania Discovery (etap 06);
  - sekcje UX (etap 09) i marketing (etap 10) z allowlistą bloków.
  Typy bez ścieżki zastosowania można tylko odrzucić; przycisk „Zastosuj” ma `aria-disabled` i wyjaśnienie.
- Kontekst zawiera tylko:
  - brief;
  - zatwierdzony snapshot;
  - materiały z ręczną zgodą „Użycie w AI” (domyślnie brak);
  - żądaną sekcję.
  Treść jest neutralizowana jako dane, a lokalne identyfikatory K/S są mapowane po stronie serwera. Obowiązuje limit tokenów.
- Walidacja przed zapisem:
  - rozmiar, JSON i schemat;
  - `source_refs` wyłącznie z bieżącego kontekstu (cudze lub zmyślone ID są odrzucane);
  - fakt bez źródła staje się hipotezą;
  - flaga „Podejrzana treść” przy prompt injection;
  - URL-e są usuwane.
- Joby `ai_generate`:
  - idempotencja (`request_token` → jeden przebieg i jeden job);
  - retry z backoffem i `Retry-After`;
  - anulowanie, także w trakcie wywołania;
  - checkpoint surowej odpowiedzi i wznowienie po crashu bez ponownego wywołania;
  - budżet dzienny (globalny i per projekt) sprawdzany przed wywołaniem.
- Logi `ai_calls` zawierają wyłącznie metadane: tokeny, koszt, latencję i wynik. Bez treści i sekretów.

**UI** (zakładka „Propozycje AI”):
- stan konfiguracji i limitów;
- formularz zlecenia;
- przebiegi ze stanami loading / error / cancelled i wersją wejścia;
- przegląd propozycji: źródła, flagi, diff względem bazy, ostrzeżenie o nieaktualnej bazie, akceptacja z poprawką, odrzucenie;
- przełącznik zgody na AI na stronie materiału.

Szczegóły: `AI_CONTRACT.md`.

## Migracja
`0004_ai` została zastosowana (3 nowe tabele, addytywnie: `generation_runs`, `generation_proposals`, `ai_calls`).
- Backup przed: `backups/local-20261110-0640-pre0004.sql` (586204 B, sha256 78f262e578bb1f9b…, 0600, poza repo). Testowe odtworzenie zgodne: 22 tabele.
- Backup po: `local-20261110-0640-post0004.sql` (592724 B). Testowe odtworzenie zgodne: 25 tabel. Baza testowa usunięta.
- Drugie uruchomienie migracji: „Zastosowane: brak”.

## Testy (dane syntetyczne, tryb fixture + HTTP mock)
| Test | Wynik |
|---|---|
| `ai_integration.php` — konfiguracja i unconfigured, kontekst (snapshot, zgoda, limit), idempotencja, fixture: zły JSON, brak źródeł, cudzy source_id, injection, za duży kontekst i odpowiedź; timeout, 429, 5xx, 401, budżet, anulowanie, restart po checkpoincie, mock HTTP obu formatów, brak sekretów w bazie, konflikt base_revision, role, IDOR | 54/54 |
| `http_ai.sh` — zgoda na AI, nonce, ten sam token → jeden przebieg i job, worker w izolowanym procesie, akceptacja z poprawką, 409 konflikt, anulowanie i ponowienie, viewer, IDOR, podmieniony generator | 32/32 |
| `ui_stage05.mjs` — stany fixture / unconfigured / off, klawiatura, loading / error / cancelled, injection, sekcja, konflikt, 9 widoków × 4 szerokości, tekst 200%, kontrast, viewer | 71/71 |
| Kontrakt live `wp bstorm ai contract` | **NOT_RUN** (exit 2; brak konfiguracji live — wymaga decyzji właściciela) |
| Regresja 01–04: `integration`, `http_smoke`, `sources_integration`, `http_sources`, `pdf_real`, `ui_check`, `ui_stage02`, `ui_stage03`, `knowledge_integration`, `http_knowledge`, `ui_stage04` | 26, 23, 55, 38, 13, 12, 84, 54, 45, 34, 78 — wszystkie PASS |
| Lint i build: `php -l` (77 plików), `bash -n`, `node --check`, JSON schematów, kompilacja Blade, `yarn build`, `composer validate`, skan sekretów | OK |

## Kryteria
- **C1 PASS** — propozycja ma schemat, wersję wejścia, wersję promptu, źródła i widoczny tryb fixture/live (C1a–c, Q11, Q13, UI R2, P1).
- **C2 PASS** — zły JSON, cudze `source_refs` i instrukcje z materiałów nie są ani wykonywane, ani publikowane (E1–E5, F1–F2). Akceptacja nie zatwierdza; konflikt nie nadpisuje.
- **C3 PASS** — limity, retry, anulowanie i odzyskiwanie jobów działają (J1–J9, H3–H8); w logach brak sekretów (H5, H9, Q2).
- **G1–G9 PASS** — szczegóły w `STAGE-05.json`.

## Ryzyka
- AI live nie jest skonfigurowane. Kontrakt live (`wp bstorm ai contract`) jest osobnym testem do uruchomienia po decyzji właściciela, która obejmuje:
  - wybór dostawcy i modelu;
  - zakres danych i politykę dostawcy (`BSTORM_AI_DATA_SCOPE_ACK`);
  - ceny i budżet.
  Do tego czasu żadne materiały (w tym PDF Vakpol) nie trafiają do zewnętrznego modelu.
- Szacunek tokenów kontekstu (znaki / 4) jest przybliżony. Twardy limit odpowiedzi to `max_output_tokens` u dostawcy.
- Propozycje pytań Discovery i sekcji raportów są tylko do przeglądu i odrzucenia. Zastosowanie pojawi się w etapach 06 oraz 09–10.
- `http_sources.sh` (etap 03) nie sprząta po sobie danych `TEST-S03H`; po regresji usunięto je ręcznie (test bez zmian).
- Worker działa przez WP-CLI (`wp bstorm jobs work`). Harmonogram na produkcji (cron lub systemd) jest do ustalenia przy wdrożeniu.

## Do zrobienia przez użytkownika
- Commit `public/build/**`, `composer.json`, `composer.lock` i nowych plików etapu.
- Decyzja o AI live: konfiguracja stałych `BSTORM_AI_*` w `wp-config.php` (poza repo), a następnie `wp bstorm ai contract`.

## Następny krok
Etap 06: Discovery Studio. Propozycje `discovery_question` z tego silnika mają się stać pytaniami po akceptacji, przez tę samą kontrolę wersji.
