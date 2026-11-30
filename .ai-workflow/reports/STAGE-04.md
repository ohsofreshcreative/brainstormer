# STAGE-04 — Wspólna baza wiedzy i wersjonowanie

- Status: **done** (zakres: lokalnie)
- Integracje live: AI nieskonfigurowane, FigJam niezweryfikowany, API Christie niedostępne
- Data: 2026-11-10 · commit bazowy `513488a`, zmiany niezacommitowane · deploy: nie

## Wynik
**Wpisy i rewizje**
- Wpis wiedzy ma niemutowalne rewizje: typ (fakt, hipoteza, rekomendacja, luka), jedna z 7 kategorii (firma, cele, odbiorcy, konkurencja, SWOT, pozycjonowanie, wartość), status (do przeglądu, zatwierdzony, odrzucony).
- Każda edycja tworzy nową rewizję do przeglądu; zatwierdzona obowiązuje do czasu zatwierdzenia następnej.
- Fakt wymaga źródła. Pozostałe typy bez źródła mają jawny znacznik „Brak evidence”.
- Ocena pewności jest subiektywna i nie wpływa na typ ani zatwierdzenie.
- Działa ręcznie, bez Discovery. Historia i porównanie dowolnych dwóch rewizji (diff).

**Źródła**
- Referencja wskazuje konkretny fragment: wersję materiału, stronę lub wiersze i kopię cytatu — albo notatkę projektu.
- Referencje spoza projektu, nieistniejące, zmyślone i URL-e są odrzucane (422).
- Materiał lub notatka użyte jako źródło nie mogą zostać usunięte.
- Przy fragmencie materiału jest link „Użyj jako źródło wiedzy”.

**Konflikt dwóch sesji**
- Optimistic locking z blokadą wiersza. Zapis na nieaktualnej wersji nie nadpisuje niczego: trafia do zapisów odłożonych, a użytkownik widzi diff i decyduje (zapisz jako nową rewizję / odrzuć).
- Test 3 równoległych procesów: dokładnie 1 rewizja i 2 zapisy odłożone.

**Snapshoty, zależności, konflikty źródeł**
- Snapshot = rewizja projektu: zatwierdzone rewizje + SHA-256. Późniejsze edycje go nie zmieniają; naruszenie jest wykrywane.
- Zależność wpis → sekcja raportu. Zmiana zatwierdzenia tworzy zdarzenie i znaczniki stale dla wszystkich zależnych sekcji UX i marketing. **Treść sekcji nie jest zmieniana.**
- Rozbieżne źródła zapisuje się jako konflikt; wpis w konflikcie nie może zostać zatwierdzony. Rozstrzygnięcie wymaga uzasadnienia, a przegrany wpis jest odrzucany, nie usuwany.

Szczegóły: `KNOWLEDGE_SCHEMA.md`.

## Migracja
`0003_knowledge` została zastosowana (10 nowych tabel, addytywnie).
- Backup przed i po: `backups/local-20261110-0612-pre0003.sql`, `local-20261110-0613-post0003.sql` (0600, poza repo).
- Testowe odtworzenie z obu backupów zgodne (12 i 22 tabele bstorm). Drugie uruchomienie migracji niczego nie zmienia.

## Testy (dane syntetyczne)
| Test | Wynik |
|---|---|
| `knowledge_integration.php` — rewizje, refs spoza projektu, dwie sesje + 3 procesy równolegle, snapshot po edycji, stale UX/marketing bez zmiany treści, konflikty źródeł, role, IDOR, archiwum, audyt | 45/45 |
| `http_knowledge.sh` — nonce, fakt bez źródła, ref z innego projektu, dwa logowania → zapis odłożony, porównanie, przegląd, snapshot po edycji, konflikt źródeł, IDOR, viewer, XSS | 34/34 |
| `ui_stage04.mjs` — klawiatura, stany, 11 widoków × 4 szerokości, tekst 200%, kontrast, viewer | 78/78 |
| Regresja 01–03: `integration`, `http_smoke`, `sources_integration`, `http_sources`, `pdf_real`, `ui_check`, `ui_stage02`, `ui_stage03` | 26, 23, 55, 38, 13, 12, 84, 54 — wszystkie PASS |
| Lint i build: `php -l`, `bash -n`, `node --check`, kompilacja Blade, `yarn build`, `composer validate` | OK |

## Kryteria
- **C1 PASS** — typ, numer rewizji, status i źródło albo jawny brak evidence przy każdej rewizji; fakt bez źródła i refs spoza projektu → 422.
- **C2 PASS** — historia i snapshot odtwarzają dawny stan; konflikt dwóch zapisów nie gubi danych (również przy 3 procesach).
- **C3 PASS** — zmiana wspólnego celu oznacza sekcje UX i marketing jako stale; hash sekcji z ręcznymi poprawkami bez zmian.
- **G1–G9 PASS** — szczegóły w `STAGE-04.json`.

## Ryzyka
- Sekcje raportów jeszcze nie istnieją: kontrakt zależności testowany na tymczasowej tabeli; integracja w etapach 09–11.
- UI potwierdzania znaczników stale powstanie w edytorze raportu (etap 11); API jest gotowe.
- Formularz pokazuje do 300 fragmentów bieżących wersji materiałów.
- Limity i retencja (ADR-001 pkt 8–9) czekają na akceptację właściciela.

## Do zrobienia przez użytkownika
- Commit `composer.json`, `composer.lock`, `public/build/**` i nowych plików etapu.

## Następny krok
Etap 05: silnik generowania AI. Wyniki AI zapisywać jako rewizje wiedzy `origin=ai` ze statusem do przeglądu — nigdy automatyczne zatwierdzenie.
