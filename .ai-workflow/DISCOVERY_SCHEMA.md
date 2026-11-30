# DISCOVERY_SCHEMA — Discovery Studio (etap 06)

Przygotowanie i przebieg warsztatu Discovery w całości w aplikacji. FigJam nie jest wymagany (wymiana z FigJam to etap 07 i używa eksportu opisanego niżej). Kod: `app/Brainstormer/Discovery/*`, `app/Brainstormer/Http/DiscoveryController.php`, widoki `resources/views/brainstormer/discovery/*`, migracja `0005_discovery`.

## Uproszczony ekran (2026-11-10, decyzja właściciela)
`/projekty/{uuid}/discovery` to jeden warsztat na projekt: najstarsza sesja albo nowa, tworzona automatycznie z sekcjami `Discovery\Catalog::DEFAULT_SECTIONS` (Firma i model biznesowy, Klienci i grupy docelowe, Konkurencja i rynek, Oferta i wyróżniki, Cele projektu i mierniki sukcesu, Struktura i funkcjonalności strony, Treści, marka i komunikacja).
- **Wygeneruj pytania** (wszystkie sekcje albo jedna) zleca generator `discovery_plan` (prompt `discovery_plan.v1`): brief, materiały z „AI dozwolone” i istniejące pytania sekcji (bez powtórzeń). Wynik trafia od razu do sekcji jako robocze pytania w imieniu osoby zlecającej (`origin` ai/ai_fixture, powiązanie z propozycją).
- Pytania edytuje się w miejscu (wersjonowanie i `lock_version` jak wyżej), usuwa (miękko) i dopisuje ręcznie; sekcje można dodawać, zmieniać nazwę i usuwać.
- **Eksportuj do FigJam** = świadome zatwierdzenie bieżącego zestawu i przejście do zakładki FigJam (plik dla pluginu, import odpowiedzi bez zmian).
- Widoki sesji, sugestii braków i propozycji AI nie są linkowane; stare adresy `/discovery/{sesja}/…` działają.

## Model
| Pojęcie | Tabela | Zasada |
|---|---|---|
| **DiscoverySession** | `discovery_sessions` | Tytuł, cel warsztatu, zakres, agenda, status, `set_version` (wersja zestawu), `approved_set_version`, `lock_version` (dane sesji), pochodzenie kopii. Usunięcie miękkie. |
| Sekcja | `discovery_sections` | Grupa pytań z kolejnością (`position`). Usunięcie sekcji przenosi pytania do „Bez sekcji”. |
| **Pytanie** | `discovery_questions` | Stabilny UUID przez całe życie pytania, kategoria = obszar wiedzy (`Knowledge\Catalog::CATEGORIES`), `selected` (w zestawie), `version`, `lock_version`, `origin`, opcjonalnie `proposal_id`. Usunięcie miękkie (`deleted`), z przywróceniem. |
| Wersja pytania | `discovery_question_versions` | Niemutowalna kopia treści, kategorii i notatki przy każdej zmianie treści (v1 przy utworzeniu). Przeniesienie do innej sekcji nie tworzy wersji. |
| **Odpowiedź** | `discovery_answers` | Każdy zapis = nowa, niemutowalna wersja: stan, treść, źródło, notatka źródła, autor, czas, `question_version` (której wersji pytania dotyczy). Bieżąca odpowiedź = najwyższa wersja. |
| Eksport | `discovery_exports` | Niezmienny snapshot JSON zatwierdzonego zestawu: wersja eksportu, wersja zestawu, zakres, SHA-256. |

## Słowniki (`Discovery\Catalog`)
- **Status sesji:** `draft` → `approved` (zatwierdzony zestaw) → `completed` (warsztat zakończony; można wznowić do `approved`). Każda zmiana zestawu (pytanie, kolejność, sekcja, wybór) podbija `set_version` i cofa sesję do `draft`. Widok pokazuje wtedy, że zatwierdzona wersja jest nieaktualna.
- **Stan odpowiedzi:**
  - `empty` (brak odpowiedzi; także brak wiersza);
  - `answered` (wymaga treści);
  - `unknown` (nie wiadomo; treść opcjonalna);
  - `not_applicable` (nie dotyczy; treść opcjonalna).

  Stany są rozłączne: pusta ≠ nieznana ≠ nie dotyczy.
- **Źródło odpowiedzi:** `workshop`, `client`, `internal` (ręczne) oraz `copy` (tylko przy duplikacji).
- **Pochodzenie pytania:** `manual`, `suggested` (z braków), `ai`, `ai_fixture`, `copy`.
- **Limity:** tytuł ≤ 190 znaków, treść pytania ≤ 1000, pola długie ≤ 10 000, ≤ 200 pytań i ≤ 30 sekcji na sesję.

## Współbieżność
- **Dane sesji i pytania:** `lock_version`. Zapis na nieaktualnej wersji → 409 `conflict`; widok pokazuje wersję aktualną obok niezapisanej wersji użytkownika.
- **Zestaw:** każda akcja zmieniająca zestaw wysyła `set_version`. Rozbieżność → 409 `set_conflict`. Operacje wykonuje `withSession` w transakcji z `SELECT … FOR UPDATE` na sesji.
- **Odpowiedź:** formularz wysyła `base_version` (bieżąca wersja odpowiedzi). Zapis blokuje pytanie `FOR UPDATE`; rozbieżność → 409 `answer_conflict` z aktualną odpowiedzią. Treść użytkownika zostaje w formularzu, a kolejny zapis tworzy następną wersję. Test: 3 równoległe procesy → dokładnie 1 zapis i 2 konflikty.
- **Zapis identyczny** z bieżącym nie tworzy nowej wersji (pytanie i odpowiedź).

## Generowanie i braki
- **Pytania z AI:**
  - Generator `discovery_questions` (etap 05) przyjmuje opcjonalny parametr `session`. Propozycje są wtedy przypięte do sesji (`target_id` = UUID sesji).
  - Pytanie trafia do sesji dopiero po akceptacji. Można wtedy poprawić treść i obszar; pytanie dostaje v1, `origin` `ai`/`ai_fixture` i powiązanie z propozycją.
  - Propozycja bez sesji wymaga wyboru sesji (`session_required`).
  - Jeśli sesję usunięto po wygenerowaniu propozycji, akceptacja kończy się konfliktem (`proposal_stale`).
- **Braki (`Gaps`):**
  - Dla każdego obszaru wiedzy liczone są: zatwierdzone wpisy wiedzy, pytania w zestawie i odpowiedzi. Obszar bez wiedzy i bez pytań jest oznaczony.
  - Sugestie (maks. 10) mają kolejność:
    1. pytania uzupełniające do odpowiedzi „nie wiadomo”;
    2. wpisy wiedzy typu `gap`;
    3. ogólne pytania dla obszarów bez pokrycia.
  - Sugestie są informacyjne i nie wymuszają odpowiedzi. Dodanie sugestii wymaga kliknięcia i jest walidowane po stronie serwera po kluczu (podmieniony klucz → 409).

## Duplikacja
Nowa sesja dostaje nowe UUID sesji, sekcji i pytań. Pytania startują od v1 z `source_question_id`, a zestaw wymaga ponownego zatwierdzenia. Odpowiedzi są kopiowane **tylko** po zaznaczeniu pola wyboru (domyślnie odznaczone). Kopia dostaje nowe UUID, źródło `copy` i `copied_from_answer_id`, a jej autorem jest osoba kopiująca. Oryginał się nie zmienia.

## Eksport (`brainstormer.discovery.v1`)
- **Warunki:**
  - Eksport wymaga sesji w stanie `approved`/`completed` z `approved_set_version = set_version`. Inaczej → 409 `set_not_approved`.
  - Zakres to lista UUID sekcji (`bez-sekcji` dla pytań bez sekcji). Wartość spoza sesji lub pusta lista → 422.
  - Do eksportu trafiają tylko pytania z zestawu.
- **Opcje:** dołączenie bieżących odpowiedzi i notatek prowadzącego.
- **Struktura:**
  ```
  { format, export{uuid, version, created_at}, project{uuid}, session{uuid, title, goal, scope, agenda, set_version, approved_at},
    scope{sections[], include_answers, include_help},
    sections[{uuid|null, title, position, questions[{uuid, version, position, category, text, help?,
      answer?{uuid, version, state, text, source, for_question_version} | {state: "empty"}}]}] }
  ```
- **Zapis i pobieranie:**
  - `version_no` rośnie w obrębie sesji.
  - Payload i SHA-256 są zapisane w bazie. Podgląd pokazuje zgodność sumy (`intact`).
  - Pobranie: JSON jako `attachment`, nagłówki `Cache-Control: private, no-store`, `X-Bstorm-Sha256`, CSP sandbox; tylko dla członków projektu; zdarzenie w audycie.
  - **Nic nie jest wysyłane automatycznie.**

## Uprawnienia i audyt
- **Odczyt:** `ProjectPolicy::canView`.
- **Zapis:** `canEdit` (owner/editor lub `manage_projects`). Viewer-członek widzi sesję, warsztat i eksporty bez formularzy; POST → 403.
- **Ograniczenia:**
  - Projekt zarchiwizowany jest tylko do odczytu (`project_archived`).
  - Każde zapytanie jest zawężone `project_id` i `session_id`: sesja, pytanie lub eksport z innego projektu → 404.
- **Audyt:** zdarzenia `discovery.*` z UUID obiektów, bez treści odpowiedzi.

## Trwałość
Cały stan jest w MySQL, a każde żądanie czyta go z bazy. Test P1 odczytuje sesję, pytania i odpowiedzi w nowym procesie PHP, co odpowiada restartowi.
