# STAGE-08 — Synteza Discovery i przegląd wiedzy

Status raportu: **done** (zakres lokalny) · live: **not_verified** (FigJam: blocker z etapu 07; AI: not_configured — etap nie wymaga live) · Data: 2026-11-10
Środowisko: LocalWP `http://brainstormer.local/brainstormer/`, MySQL 8.4.0, PHP 8.5; git `513488a` (zmiany niezacommitowane); testy przeglądarkowe w chrome-headless-shell (Playwright cache 1254), wyłącznie headless.

## Wynik
Pipeline **odpowiedzi → propozycje → wiedza → snapshot do strategii** działa lokalnie, także bez FigJam. Szczegóły kontraktu są w `.ai-workflow/SYNTHESIS.md`.

- **Synteza** (`SynthesisService`) — lokalna i ekstrakcyjna, bez AI:
  - odpowiedź od klienta, z warsztatu albo z importu FigJam → **fakt**, a jego źródłem jest wersja odpowiedzi;
  - ustalenie zespołu, kopia z innej sesji, nieznane źródło → **hipoteza** z flagą;
  - brak odpowiedzi lub „nie wiadomo” → **brak** i pytanie uzupełniające (nigdy fakt);
  - różne odpowiedzi na to samo pytanie w kilku sesjach → **sprzeczność** z obiema wersjami jawnie, pytanie rozstrzygające, a sprzeczne odpowiedzi zostają hipotezami;
  - zgodne odpowiedzi łączą się w jeden wniosek z kilkoma źródłami;
  - „nie dotyczy” wyklucza brak dla danego pytania;
  - podsumowanie podaje liczniki według obszarów i sesji oraz liczbę odpowiedzi z FigJam.
- **Pochodzenie.** Nowe referencje wiedzy `answer:` i `question:` (`SourceRefs`, migracja 0007):
  - lokator zawiera sesję, pytanie, wersję odpowiedzi, źródło i node FigJam;
  - pytanie bez odpowiedzi nie jest evidence.
- **Ponowna synteza:**
  - pomija wpisy już zaakceptowane z tym samym wejściem i nie duplikuje oczekujących propozycji;
  - zmieniona odpowiedź daje aktualizację tego samego wpisu z `base_revision_id`;
  - brak, który dostał odpowiedź, przechodzi w fakt w tym samym wpisie.
- **Przegląd** (`ReviewService`, widok **Synteza** w projekcie):
  - edycja z wersją; oryginał zostaje zachowany;
  - akceptacja tworzy rewizję wiedzy i ją zatwierdza:
    - atomowe przejęcie — podwójne kliknięcie zwraca „już zapisano”, równoległa akceptacja dostaje 409, przerwana akceptacja jest przejmowana bez duplikatu;
    - konflikt `base_revision` niczego nie nadpisuje — „Odśwież względem bieżącej rewizji” i ponowna decyzja;
  - odrzucenie sprzeczności wymaga uzasadnienia;
  - decyzja zbiorcza rozstrzyga każdą pozycję niezależnie.
- **Snapshot do strategii** (`StrategySnapshot`):
  - zawiera wyłącznie zatwierdzone rewizje;
  - przypięta lista: braki, sprzeczności zatwierdzone i nierozstrzygnięte, konflikty źródeł, pytania uzupełniające, status FigJam;
  - lista ma własną sumę SHA-256;
  - w module Wiedza snapshot jest pogrupowany i oznaczony jako „do strategii”.
- Odpowiedzi Discovery i dokumenty nie są zmieniane — synteza tylko czyta.

## Kryteria
| ID | Status | Dowód |
|---|---|---|
| C1 | PASS | Pochodzenie każdej propozycji (F11, F12, H5, U3). Rozróżnienie fakt/hipoteza/brak (F3–F8, E3, U4). Treść wniosku = dosłowna odpowiedź (F10). Podsumowanie (F13) |
| C2 | PASS | Rewizja zatwierdzona (A1). Idempotencja (A2–A4, H19, U10–U11). base_revision, batch z konfliktem, rebase i historia r1→r3 (B6–B10). Oryginalne odpowiedzi niezmienione, hash przed i po (O1) |
| C3 | PASS | Snapshot bez odrzuconych (S3, H28, U15). Sprzeczności widoczne: zatwierdzona + nierozstrzygnięta + konflikty (S4); odrzucenie sprzeczności wymaga uzasadnienia (R1, H21, U6). Lista braków z SHA-256 (S5–S7) |
| G1 | PASS | Zmiany tylko w motywie Brainstormer. Bez commitów, pushu i deployu. Nie dotykano HUNTER, Guesstimate, Fill Me In ani Christie |
| G2 | PASS | Nonce na POST (H2, H26). Viewer dostaje 403 w serwisach i HTTP (F0, E8, A5, S1, H9–H10). Bez dostępu 403, IDOR 404 (H11–H13). Viewer widzi tylko odczyt (H8, V1–V2) |
| G3 | PASS | Migracja 0007 addytywna i idempotentna. Backup przed i po migracji z restore zgodnym (sekcja Migracje). Zapis odporny na konflikt |
| G4 | PASS | Źródła walidowane względem projektu (E4–E6, H15). XSS escapowany (H6). Bez AI i bez zapisu do FigJam. Dane syntetyczne, bez sekretów |
| G5 | PASS | `php -l`, `yarn build`, testy etapu 55 + 30 + 45, pełna regresja 01–08 (26 zestawów) zielona |
| G6 | PASS | ui_stage08 45/45: klawiatura, alert/status, stany puste, 4 szerokości, tekst 200%, kontrast, viewer. 10 screenshotów w `ui-reference/stage08` |
| G7 | PASS | Statusy z bazy. Wynik decyzji zbiorczej per pozycja. Jawny status FigJam i oznaczenie syntezy jako lokalnej |
| G8 | PASS | Raport MD i JSON zgodne. SYNTHESIS.md, DATA_MODEL, KNOWLEDGE_SCHEMA, TEST_COMMANDS, PROGRESS zaktualizowane |
| G9 | PASS | Etapy 04–06 done. Etap 07 lokalnie gotowy z jawnym blockerem live, który nie blokuje 08. Żadna integracja nie została aktywowana |

## Testy
| Test | Wynik |
|---|---|
| `synthesis_integration.php` — fixture: dwie sprzeczne odpowiedzi (aplikacja vs FigJam), puste pytanie, „nie wiadomo”, nieznane źródło, ustalenie zespołu, „nie dotyczy” | 55/55 PASS |
| `http_synthesis.sh` | 30/30 PASS |
| `ui_stage08.mjs` (headless) | 45/45 PASS |
| `yarn build`, `php -l` | OK |
| Pełna regresja 01–08 w tle | 26 zestawów, wszystkie exit 0 |

### Usterki znalezione i naprawione w trakcie etapu
- **Fałszywy brak dla pytania „nie dotyczy”.** Jeśli w jednej sesji pytanie miało „nie dotyczy”, pusta kopia tego pytania w innej sesji dawała brak. Teraz „nie dotyczy” w dowolnej sesji wyklucza brak.
- **`0` zamiast NULL po akceptacji pytania uzupełniającego.** Kolumny `result_*_id` dostawały `0`. Zapis przechodzi teraz przez `$wpdb->update`, który obsługuje NULL.
- **Formularz POST na stronie przeglądu dla viewera** (bez nonce i przycisków). Teraz renderowany wyłącznie dla edytora.
- **Poziomy scroll przy tekście 200%.** Powodował go `select` filtra statusu z długimi opcjami; formularz się zawija, a `select` ma ograniczoną szerokość.
- **Podwójny komunikat błędu.** Nagłówek projektu już wyświetla `formErrors['form']`, więc usunięto własne bloki w widokach syntezy.
- **Pasek decyzji zbiorczej na telefonie.** Przy 390 px przyklejony pasek zasłaniał treść — przykleja się dopiero od `md`.

## Migracje
- **Przed:** `backups/local-20261110-0926-pre0007.sql` (678555 B, sha256 `bea508034c05455b…`, 0600). Restore testowy 34 tabel, sumy zgodne (5518127505).
- **Migracja `0007_synthesis`:**
  - nowe tabele `synthesis_runs`, `synthesis_proposals`;
  - `knowledge_source_refs.answer_id` i `question_id`;
  - `knowledge_snapshots.purpose`, `synthesis_run_id`, `extras`, `extras_hash`.

  Drugi przebieg migratora pominął wszystkie migracje.
- **Po:** `backups/local-20261110-0947-post0007.sql` (697236 B, sha256 `dde5a1d81f4b44a6…`). Restore testowy 36 tabel zgodny (8912279963). Baza `bstorm_restore_test` usunięta.

## Blokery
| Zakres | Powód | Wymagane działanie |
|---|---|---|
| figjam_live | Przeniesiony z etapu 07: brak testowego boardu i zgody na zapis karteczek. Nie blokuje etapu 08 | Operator: board testowy, import `connectors/figjam/manifest.json` w Figma desktop, scenariusz „Akceptacja live” z `FIGJAM_CONNECTOR.md` |

## Ryzyka
- Wykrywane są tylko sprzeczności w obrębie tego samego pytania. Sprzeczności semantyczne między różnymi pytaniami wymagają człowieka (konflikt źródeł) albo AI live.
- Brak insightów interpretacyjnych (świadomie, bez AI live). Wnioski to dosłowne odpowiedzi.
- Zaakceptowana sprzeczność nie wycofuje się sama, gdy odpowiedzi staną się zgodne — wymaga decyzji recenzenta.
- Snapshot i jego lista braków to dwa zapisy. Awaria między nimi zostawia zwykły snapshot, bez utraty danych.

## Wznowienie
- **Następny krok:** etap 09 — Generator UX Strategy. Wejściem jest snapshot do strategii (`purpose=strategy` + `extras`).
- Akceptacja live FigJam (etap 07) nadal czeka na działanie operatora.
- **Checkpoint:** `.ai-workflow/reports/STAGE-08.json`.
