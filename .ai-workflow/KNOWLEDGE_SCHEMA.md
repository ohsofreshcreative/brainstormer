# KNOWLEDGE_SCHEMA — wspólna baza wiedzy (etap 04)

Wspólna wiedza projektu, z której korzystają oba raporty (UX Strategy i Marketing Strategy, D04). Baza nie wymaga Discovery: wpisy można tworzyć ręcznie (`origin = manual`; `discovery` i `ai` dojdą w etapach 05–08). Kod: `app/Brainstormer/Knowledge/*`, migracja `0003_knowledge`.

## Model
| Pojęcie | Tabela | Zasada |
|---|---|---|
| **KnowledgeItem** | `knowledge_items` | Tożsamość wpisu (UUID), kategoria, `current_revision_id` (ostatnio zapisana), `approved_revision_id` (obowiązująca), `lock_version`. |
| **KnowledgeRevision** | `knowledge_revisions` | **Treść niemutowalna**: typ, kategoria, tytuł, treść, ocena pewności, evidence, uwagi, opis zmiany, `base_revision_id`. Zmieniają się tylko pola przeglądu (status, kto/kiedy, notatka). |
| Source ref | `knowledge_source_refs` | Referencja rewizji do fragmentu (`source_version_id + page + fragment_index` + kopia lokatora i cytatu) albo notatki projektu; od etapu 08 także wersji odpowiedzi Discovery (`answer:`, lokator: sesja/pytanie/wersja/źródło/node FigJam) i pytania Discovery (`question:` — tylko wskazanie braku, nie evidence). Synteza: `SYNTHESIS.md`. |
| Zapis odłożony | `knowledge_pending_edits` | Wersja, która przegrała konflikt edycji — pełna treść + wersja bazowa; decyzja: `applied` / `discarded` (rekord zostaje). |
| Snapshot | `knowledge_snapshots`, `knowledge_snapshot_items` | Rewizja projektu: pary wpis → zatwierdzona rewizja + SHA-256. |
| Konflikt źródeł | `knowledge_conflicts` | Dwa sprzeczne wpisy (z rewizjami z chwili zgłoszenia), opis, rozstrzygnięcie z uzasadnieniem. |
| Zależność | `knowledge_dependencies` | Wpis → cel (`target_type`, `target_id`, `document_type` ux/marketing), `based_on_revision_id`. |
| Zdarzenie zmiany | `knowledge_change_events` | `approved` (nowa zatwierdzona rewizja) albo `withdrawn` (zatwierdzenie wycofane). |
| Znacznik stale | `stale_marks` | Zdarzenie × zależna sekcja; `open` → `acknowledged`. |

## Słowniki (`Catalog`)
- **Typ:** `fact` (wymaga ≥ 1 źródła), `hypothesis`, `recommendation`, `gap`.
- **Kategoria:** `company`, `goals`, `audience`, `competition`, `swot`, `positioning`, `value`.
- **Status rewizji:** `review` → `approved` | `rejected`.
- **Ocena pewności:** `low` / `medium` / `high` / brak. Jest to subiektywna ocena autora, opisana tak w UI. **Nie wpływa na typ, status ani zatwierdzenie.** Hipoteza z wysoką pewnością pozostaje hipotezą.
- **Evidence:** `sourced` (są referencje) albo `none` — jawny brak, widoczny w UI jako „⚠ Brak evidence”.

## Reguły
1. **Brak źródła to nie fakt.** Zapis lub zatwierdzenie faktu bez referencji będącej evidence (fragment, notatka, odpowiedź Discovery) kończy się 422 `fact_requires_source`.
2. **Każda zmiana treści tworzy nową rewizję** `n+1` ze statusem `review`.
   - Zatwierdzona rewizja obowiązuje dalej (snapshoty i raporty), dopóki nowa nie zostanie zatwierdzona.
   - Zapis identyczny z poprzednim kończy się 422 `no_changes`.
3. **Przegląd dotyczy bieżącej rewizji.**
   - `approve`: `approved_revision_id` przechodzi na bieżącą rewizję.
   - `reject` bieżącej zatwierdzonej rewizji: `approved_revision_id = NULL` (wycofanie).
   - Wpis z otwartym konfliktem źródeł nie może zostać zatwierdzony (409 `conflict_open`).
4. **Izolacja projektu.**
   - Każde zapytanie ma `project_id`.
   - Każda referencja jest weryfikowana w tym samym projekcie:
     - fragment musi należeć do aktywnej, nieusuniętej wersji materiału projektu;
     - notatka musi należeć do projektu i nie być usunięta.
   - Inne tokeny, w tym URL, są odrzucane (422 `ref_outside_project`).
   - W kontekście innego projektu wpis, snapshot czy konflikt zwraca 404.
5. **Źródła w użyciu.**
   - Referencja do fragmentu zapisuje wiersz `source_references`, więc materiał nie może zostać usunięty (409 `source_in_use`).
   - Notatka będąca źródłem również nie może zostać usunięta (409 `note_in_use`).
   - Dzięki temu historia rewizji pozostaje kompletna.
6. **Uprawnienia.**
   - Odczyt: `ProjectPolicy::canView`.
   - Zapis, przegląd, konflikty i snapshoty: `canEdit` i projekt `active` (archiwum → 409).
   - Wszystkie POST-y wymagają nonce projektu.

## Optimistic locking i konflikt dwóch sesji
- Formularz edycji wysyła `lock_version` i `base_revision`. Zapis odbywa się w transakcji z `SELECT … FOR UPDATE` na wpisie.
- **Niezgodna wersja:**
  - transakcja jest wycofywana;
  - wysłana treść trafia do `knowledge_pending_edits`;
  - odpowiedź 409 przekierowuje na stronę porównania (bieżąca rewizja ↔ „Twoja wersja”);
  - użytkownik wybiera „Zapisz moją wersję jako rewizję n+1” albo „Odrzuć”.
- Nic nie jest nadpisywane po cichu (brak last-write-wins). Odrzucony zapis odłożony zostaje w bazie dla audytu.
- Decyzja przeglądu na nieaktualnej wersji zwraca 409 (nic do zgubienia — tylko ponowienie decyzji).
- **Test współbieżności:** 3 procesy zapisują tę samą wersję jednocześnie. Wynik: dokładnie 1 nowa rewizja i 2 zapisy odłożone.

## Porównanie rewizji
`/wiedza/{wpis}/porownaj?od=&do=` pokazuje:
- tabelę pól (typ, kategoria, pewność, evidence);
- diff liniowy (LCS, `Support\TextDiff`) tytułu, treści i uwag;
- źródła dodane, usunięte i zachowane.

Zmiany są oznaczone znakiem +/− i tekstem dla czytników ekranu, nie tylko kolorem. Ten sam diff służy stronie zapisu odłożonego.

## Snapshot = rewizja projektu
- `SnapshotService::create` zapisuje w jednej transakcji (odczyt z blokadą współdzieloną) pary wpis → `approved_revision_id`.
- Rewizje do przeglądu i odrzucone nie wchodzą do snapshotu. Pusty snapshot zwraca 422 `nothing_approved`.
- Odczyt snapshotu łączy przypięte rewizje, więc **późniejsze edycje i zmiany zatwierdzeń nie zmieniają snapshotu**.
- `verify()` przelicza SHA-256 par; naruszenie zapisu jest wykrywane.
- Raporty (etapy 09–10) zapisują `knowledge_snapshot_id` dokumentu (ARCHITECTURE: StrategyDocument).

## Zależności i stale (kontrakt dla etapów 09–11)
- Generator lub edytor raportu rejestruje, z których wpisów korzysta sekcja:
  `DependencyService::link($userId, $project, $itemId, 'section', $sectionUuid, 'ux'|'marketing')`.
  `based_on_revision_id` = zatwierdzona rewizja z chwili rejestracji.
- Zmiana `approved_revision_id`, czyli zatwierdzenie nowej rewizji albo wycofanie, wywołuje w tej samej transakcji `recordChange`:
  - powstaje `knowledge_change_events`;
  - dla **każdej** zależnej sekcji (UX i marketing jednocześnie) powstaje `stale_marks` ze statusem `open`.
- **Serwis nie dotyka treści sekcji.** Pisze wyłącznie `stale_marks`. Test: tabela sekcji z ręcznymi poprawkami ma identyczny hash przed i po zmianie celu.
- Edytor odczytuje znaczniki przez `DependencyService::staleFor(projectId, 'section', uuid)` i proponuje aktualizację z diffem (etap 11).
- Po decyzji użytkownika wywołuje `acknowledge`: znacznik dostaje status `acknowledged`, a zależność wskazuje nową rewizję. Treść sekcji zmienia wyłącznie jawna akcja użytkownika.
- Zapis nowej rewizji bez zatwierdzenia **nie** oznacza sekcji stale.
- Moduł Wiedza pokazuje listę sekcji do przejrzenia i zależności wpisu (do etapu 09 lista jest pusta).

## Konflikty źródeł
- Zgłoszenie na stronie wpisu wskazuje drugi wpis i opis rozbieżności. Oba wpisy zostają; duplikat otwartego konfliktu zwraca 409.
- **Rozstrzygnięcie** wymaga decyzji i uzasadnienia (422 bez niego):
  - `keep_a` / `keep_b`: bieżąca rewizja przegranego wpisu zostaje odrzucona (jeśli była zatwierdzona → `withdrawn` i stale);
  - `keep_both`: różny kontekst, oba wpisy zostają.
- Zamknięcie jest warunkowe (dwie sesje nie rozstrzygną konfliktu dwa razy). Przy błędzie odrzucenia konflikt wraca do otwartych.
- Wpisy nie są usuwane — ich rewizje i źródła zostają do wglądu.

## Audyt
`activity_events` zapisuje: `knowledge.create|revise|approve|reject|edit_conflict|pending_applied|pending_discarded|conflict_open|conflict_resolve|snapshot|stale_acknowledged`. Każde zdarzenie ma UUID obiektu i numery rewizji, bez treści wpisów.

## UI (`/brainstormer/projekty/{uuid}/wiedza`)
- **Wpisy:** liczniki statusów, filtry (szukaj, kategoria, typ, status), banery (konflikty, zapisy odłożone, sekcje do przejrzenia), lista wg kategorii.
- **Nowy wpis i edycja:** typ, kategoria, tytuł, treść, źródła (lista wielokrotnego wyboru z fragmentami i notatkami), uwagi o evidence, ocena pewności, opis zmiany.
- **Wpis:** bieżąca rewizja, źródła z cytatami, informacja o obowiązującej rewizji, przegląd, historia z porównaniem, konflikty, zależne sekcje.
- **Konflikty, Snapshoty;** globalne `/brainstormer/wiedza` (wybór projektu).
- Z materiału: „Użyj jako źródło wiedzy” przy fragmencie.

## Ograniczenia
- Wpisów nie usuwa się — wycofanie odbywa się przez odrzucenie, a historia jest kompletna.
- Potwierdzanie znaczników stale ma API (`acknowledge`), a UI powstanie w edytorze raportu (etap 11).
- Wybór źródeł pokazuje do 300 fragmentów bieżących wersji materiałów. Fragmenty starszych wersji pozostają w istniejących referencjach.
