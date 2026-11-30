# STAGE-06 — Discovery Studio

- Status: **done** (zakres: lokalnie)
- Integracje live: **AI nieskonfigurowane** (pytania z AI tylko w trybie FIXTURE), FigJam niezweryfikowany (wymiana: etap 07), API Christie niedostępne
- Data: 2026-11-10 · commit bazowy `513488a`, zmiany niezacommitowane · deploy: nie

## Wynik
**Sesja Discovery** (całość w aplikacji, FigJam niewymagany)
- Cel warsztatu, zakres, agenda; status `draft` → `approved` → `completed` (wznowienie możliwe).
- Sekcje z kolejnością, pytania z **stabilnym UUID**, obszarem wiedzy, notatką prowadzącego, pochodzeniem (ręczne / z sugestii / AI / kopia).
- Zestaw pytań wersjonowany (`set_version`): zatwierdza się wybrane pytania („W zestawie”) w konkretnej wersji; każda zmiana po zatwierdzeniu cofa sesję do szkicu i jest widoczna w UI.

**Edycja i wersje**
- Edycja treści = nowa niemutowalna wersja pytania (historia z autorem i opisem zmiany); zapis bez zmian nie tworzy wersji.
- Dodawanie, usuwanie (miękkie, z przywróceniem), kolejność góra/dół, przenoszenie między sekcjami, sekcje dodawane / przemianowywane / usuwane (pytania → „Bez sekcji”).
- Konflikty: `lock_version` (sesja, pytanie) i `set_version` (zestaw) → 409; widok pokazuje aktualną wersję obok niezapisanej wersji użytkownika.

**Warsztat i odpowiedzi**
- Stany rozłączne: brak odpowiedzi / odpowiedź / nie wiadomo / nie dotyczy (radio, dostępne z klawiatury); „Odpowiedź” wymaga treści.
- Każdy zapis = nowa wersja z autorem, źródłem (warsztat / klient / zespół), notatką „kto/skąd” i wersją pytania, której dotyczy.
- Konflikt `base_version` → 409, treść użytkownika zostaje w formularzu; 3 równoległe procesy → dokładnie 1 zapis.

**Braki i sugestie** — obszary bez wiedzy i pytań oznaczone, sugerowane pytania (priorytet: „nie wiadomo” → wpisy `gap` → obszary bez pokrycia); informacyjne, nic nie wymusza odpowiedzi.

**AI (fixture)** — „Zaproponuj pytania (AI)” z sesji: propozycje przypięte do sesji, trafiają do niej dopiero po akceptacji (z możliwą poprawką treści i obszaru); usunięta sesja → konflikt; propozycja bez sesji wymaga wyboru.

**Eksport `brainstormer.discovery.v1`** — tylko z zatwierdzonego zestawu; zakres = wybrane sekcje; opcjonalnie odpowiedzi i notatki; numer wersji, stałe UUID pytań/odpowiedzi, SHA-256, snapshot niezmienny; podgląd + ręczne pobranie JSON (`no-store`, nagłówek SHA). **Nic nie jest wysyłane automatycznie.**

**Duplikacja** — nowe UUID sesji, sekcji i pytań (z odnośnikiem do oryginału), zestaw do ponownego zatwierdzenia; odpowiedzi kopiowane **tylko** po zaznaczeniu (domyślnie wyłączone), jako nowe wersje ze źródłem „kopia”.

Szczegóły: `.ai-workflow/DISCOVERY_SCHEMA.md`.

## Migracja
`0005_discovery` (6 tabel: `discovery_sessions`, `discovery_sections`, `discovery_questions`, `discovery_question_versions`, `discovery_answers`, `discovery_exports`) — addytywna, idempotentna.
- Backup pre: `backups/local-20261110-0656-pre0005.sql` (615734 B, 0600), restore testowy 25 tabel, checksum zgodny.
- Backup post: `local-20261110-0656-post0005.sql` (624935 B), restore 31 tabel zgodny; baza testowa usunięta.

## Kryteria
| ID | Status | Dowód |
|---|---|---|
| C1 | PASS | pytania ręczne / z sugestii / z AI edytowalne, sortowalne i wersjonowane (integracja Q/V/O/D/I, HTTP H9–H14, UI O1–O4, V1–V2) |
| C2 | PASS | działa bez FigJam; odpowiedzi i stany po restarcie (nowy proces PHP, P1) i po przeładowaniu (H17–H20, W4–W6) |
| C3 | PASS | podgląd eksportu z wersją, stałymi ID, SHA i wyłącznie wybranym zakresem (E1–E8, H23–H27, X1–X3) |
| G1–G9 | PASS | szczegóły w STAGE-06.json |

## Testy
| Test | Wynik |
|---|---|
| `discovery_integration.php` | 57/57 PASS |
| `http_discovery.sh` | 39/39 PASS |
| `ui_stage06.mjs` (headless; 10 widoków × 4 szerokości, zoom 200%, kontrast, klawiatura, viewer) | 90/90 PASS, 27 screenshotów → `ui-reference/stage06/` |
| Regresja 01–05 | 26, 23, 55, 38, 13, 45, 34, 54, 32, 12, 84, 54, 78, 71 — wszystkie PASS |
| Lint / Blade / build | OK |

Zaktualizowane testy etapu 05 (zmiana zachowania, nie regresja): `ai_integration.php` G1 (akceptacja pytania bez sesji → `session_required` zamiast `apply_unavailable`), `http_ai.sh` Q24 (projekt bez sesji → wyjaśnienie zamiast akceptacji).

## Ryzyka
- Widoki etapów 04–05 (`knowledge/form`, `conflict`, `pending`, `ai/index`, `ai/proposal`) pokazują błąd formularza dwukrotnie (nagłówek projektu + własny baner) — poza zakresem, nienaprawione.
- AI live nieskonfigurowane; FigJam live niezweryfikowany (etap 07).
- Kolejność przez przyciski góra/dół (bez przeciągania) — świadomie, w pełni z klawiatury.
- Do commitu po stronie użytkownika: nowe pliki, `public/build/**`, `composer.json/lock`.

## Następny krok
Etap 07 — dwukierunkowa wymiana Discovery z FigJam na bazie eksportu `brainstormer.discovery.v1`.
