# SYNTHESIS — synteza Discovery i przegląd wiedzy (etap 08)

## Pipeline
Odpowiedzi Discovery → `SynthesisService::build` → propozycje (`synthesis_proposals`) → przegląd (`ReviewService`) → rewizje wspólnej wiedzy → `StrategySnapshot`.

1. **Wejście.** Źródłem są bieżące wersje odpowiedzi w wybranych sesjach (domyślnie we wszystkich):
   - ręczne (warsztat, klient, zespół),
   - skopiowane z innej sesji,
   - zaimportowane z pliku FigJam (etap 07).

   Odpowiedzi są tylko czytane. Żadna wersja nie jest zmieniana ani usuwana.
2. **Grupowanie.** „To samo pytanie” to pytania z tej samej linii kopii (`source_question_id`) albo o identycznej znormalizowanej treści, nawet w różnych sesjach.
3. **Klasyfikacja.** Synteza jest ekstrakcyjna, bez AI. Treść wniosku to dosłowna odpowiedź. Treść braku lub sprzeczności to jawny szablon. Nic nie jest dopowiadane.

| Sytuacja | Propozycja | Typ wiedzy |
|---|---|---|
| Odpowiedź od klienta, z warsztatu lub z FigJam | wniosek | fakt (evidence: wersja odpowiedzi) |
| Ustalenie zespołu, kopia z innej sesji, źródło spoza katalogu | wniosek + flaga | hipoteza |
| Kilka sesji, ta sama treść | jeden wniosek z kilkoma źródłami | jak wyżej |
| Kilka sesji, różne treści | wniosek per wersja (hipoteza, flaga `contradicted`) + **sprzeczność** (wszystkie wersje jawnie) + pytanie rozstrzygające | brak |
| Brak odpowiedzi lub „nie wiadomo” we wszystkich sesjach | **brak** + pytanie uzupełniające | brak (nigdy fakt) |
| „Nie dotyczy” w którejkolwiek sesji | brak propozycji | — |

4. **Pochodzenie.** Każda propozycja ma tokeny źródeł:
   - `answer:{uuid wersji odpowiedzi}` — lokator zawiera sesję, pytanie, wersję, źródło i node FigJam (z mapy node'ów albo z opisu importu);
   - `question:{uuid}` — tylko dla braków; nie jest evidence.

   Przy edycji można dodać fragment materiału (`chunk:`) lub notatkę (`note:`). Źródła spoza projektu i w nieznanym formacie są odrzucane (`ref_outside_project`).
5. **Ponowna synteza.**
   - Zaakceptowany wcześniej wpis z tym samym wejściem jest pomijany (`unchanged`).
   - Oczekująca propozycja z tym samym wejściem nie jest duplikowana.
   - Zmienione wejście daje propozycję aktualizacji tego samego wpisu z `base_revision_id`. Brak zamieniony później w odpowiedź aktualizuje ten sam wpis, zmieniając typ brak → fakt.
   - Starsze oczekujące propozycje tego źródła są oznaczane jako `superseded`.

## Przegląd
- **Edycja propozycji:**
  - zmienia propozycję (wersja++), nie wiedzę; oryginał zostaje w `original`;
  - zapis na nieaktualnej wersji formularza → 409;
  - fakt wymaga evidence (odpowiedź, fragment albo notatka);
  - w sprzeczności typ i źródła są zablokowane.
- **Akceptacja** = decyzja recenzenta. Tworzy nową rewizję wiedzy (`origin = discovery`, notatka zmiany „Synteza Discovery …”) i ją zatwierdza. Gdy wpis ma otwarty konflikt źródeł, rewizja zostaje do przeglądu i UI pokazuje powód. Dokumenty strategii nie są zmieniane.
- **Idempotencja:**
  - atomowe przejęcie `pending → accepting` z tokenem;
  - podwójne kliknięcie i ponowione żądanie zwracają „już zaakceptowano”, bez nowej rewizji;
  - równoległe żądanie dostaje 409;
  - przejęcie przerwanej akceptacji po 600 s korzysta z zapisanego `result_item_id`, więc nie tworzy duplikatu.
- **base_revision.** Gdy bieżąca rewizja wpisu jest inna niż bazowa, propozycja przechodzi w `conflict` i nic nie jest nadpisywane. „Odśwież względem bieżącej rewizji” pokazuje bieżącą treść i wymaga ponownej decyzji.
- **Odrzucenie:** sprzeczność wymaga uzasadnienia. Ponowne odrzucenie = no-op.
- **Batch:** każda pozycja jest rozstrzygana niezależnie (accepted / already / conflict / error), do 100 pozycji. Wynik pokazywany jest raz (PRG + transient).
- Enter w polu tekstowym nie wysyła decyzji, bo domyślny przycisk formularza jest wyłączony.

## Snapshot do strategii
Powstaje przez `SnapshotService::create`, więc zawiera wyłącznie zatwierdzone rewizje. Dochodzi do niego przypięta lista `brainstormer.strategy_snapshot.v1`:
- `gap_items` i `contradiction_items` (wpisy zatwierdzone);
- `followups` (zaakceptowane pytania uzupełniające);
- `unresolved_contradictions` (sprzeczności z syntezy jeszcze nierozstrzygnięte — widoczne jako ostrzeżenie, nie jako wiedza);
- `open_conflicts` (konflikty źródeł);
- `pending_review`;
- status FigJam (`mode=file`, `live=not_verified`).

Lista ma własną sumę SHA-256 (`extras_hash`). Odrzucone propozycje do snapshotu nie trafiają.

## Decyzja (ADR w skrócie)
- **Synteza lokalna i ekstrakcyjna zamiast AI.** AI live nie jest skonfigurowane (etap 05: tylko fixture). Fixture nie analizuje treści, więc wykrywanie sprzeczności z niego byłoby fikcją.
  - Reguły deterministyczne nie wymyślają informacji i są w pełni testowalne.
  - Generator AI z etapu 05 (`knowledge_synthesis`, materiały) pozostaje osobną, jawną akcją.
- **Ograniczenie wykrywania sprzeczności.** Wykrywane są tylko różne odpowiedzi na to samo pytanie (ta sama linia kopii albo identyczna treść). Sprzeczności semantyczne między różnymi pytaniami wymagają człowieka: konflikt źródeł w module Wiedza albo, później, AI live.
- **Bez FigJam.** Workflow działa bez FigJam. Odpowiedzi z importu pliku są oznaczone node ID. Status live FigJam jest jawny na ekranach Synteza i Snapshot.
