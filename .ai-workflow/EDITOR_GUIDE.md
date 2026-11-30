# EDITOR_GUIDE — edytor plansz (etap 11, tła: etap 12)

Wspólny edytor dla raportów **UX Strategy** (`ux@1`, 9 sekcji) i **Marketing Strategy** (`marketing@1`, 12 sekcji).
Każdy typ zachowuje własny szablon i własne typy bloków, ale schemat dokumentu `bstorm.page_block.v1`, serwis zapisu i interfejs są wspólne.
To nie jest edytor wektorowy: bloki ustawia się w kontrolowanych układach planszy.

## Wejście
- Dokument → przycisk **„Otwórz edytor plansz”**. Viewer widzi tu **„Przeglądaj plansze”**.
- Adres: `/brainstormer/projekty/{projekt}/{ux|marketing}/{dokument}/edytor`.
- JS: `resources/js/bstorm-editor.js` (vanilla, ładowany warunkowo z `brainstormer.js`). Bez nowego frameworka, więc ADR nie był potrzebny.
- Bez JS: komunikat `noscript`. Odczyt i poprawki sekcji działają nadal w widoku dokumentu (formularz z etapu 09/10).

## Układ
| Strefa | Zawartość |
|---|---|
| Nagłówek | Typ raportu i nazwa, status zapisu (`role=status`: Zapisano / Niezapisane zmiany / Zapisywanie… / Błąd zapisu / Konflikt wersji / Tylko odczyt), rewizja i wersja (lock), Cofnij / Ponów / Zapisz teraz, Podgląd, Powiększenie (50–150%), Historia i przywracanie |
| Lewa | Sekcje i miniatury plansz: numer, tytuł, typy bloków, znacznik ⚠ przy przepełnieniu. Sekcje mają ↑/↓; dalej „+ Plansza w sekcji” i „+ Sekcja własna” |
| Środek | Plansza 16:9 (jednostki `cqw`, skaluje się z szerokością), pasek bloku i alert przepełnienia |
| Prawa | Inspektor z zakładkami **Treść / Układ / Tło / AI** (Tło: etap 12) |

Szerokości:
- 1440 / 1280: pełny edytor.
- 768: panele chowane przyciskami „Plansze” / „Inspektor” (`aria-expanded`).
- 390: odczyt i podstawowa edycja bez poziomego przewijania.

Animacje respektują `prefers-reduced-motion`.

## Edycja
- **Treść**: formularz generowany ze schematu bloku. Obejmuje pola tekstowe, listy (linia = pozycja), wiersze tabel z separatorem `|`, tablice obiektów (↑ ↓ Usuń +), enumy i liczby.
  - Źródła bloku (refs) pochodzą wyłącznie z wpisów wiedzy snapshotu albo z refs obecnych już w dokumencie.
  - Baseline KPI wskazuje się tylko spośród refs bloku.
  - Serwer czyści HTML i obce pola, a potem przelicza `basis` i `confidence`.
- **Typy bloków**:
  - wspólne: text, list, card, table, persona, swot, journey, ia, image;
  - tylko marketing: kpi, budget, funnel, campaign, channel.
  - Obraz wybiera się wyłącznie z materiałów projektu (podgląd `/obraz/{wersja}`; CSP sandbox, nosniff).
- **Układ planszy**:
  - `single` / `two_col` / `three_col`;
  - per blok: `span` 1–3, `size` auto/s/m/l, `align` start/center/end.
- **Struktura**:
  - plansze: dodaj, duplikuj, usuń, ukryj, przenieś;
  - bloki: dodaj, duplikuj, usuń, przenieś wcześniej/później i na poprzednią/następną planszę;
  - sekcje: przestaw, ukryj, dodaj sekcję własną (`custom_xxxxxxxx`), duplikuj, usuń własną.
  - Sekcji szablonu nie da się usunąć, tylko ukryć.
  - **Duplikat dostaje nowe ID**, a pochodzenie zapisuje się w `copied_from` (plansza i każdy blok).
- **Szkic dopuszcza braki**: niepełne bloki są zapisywane jako ostrzeżenia (`warnings`), a nie jako błąd 422. Eksport/QA może je później blokować.

## Klawiatura (alternatywa DnD)
| Gdzie | Klawisz | Akcja |
|---|---|---|
| Miniatury | ↑ / ↓ | poprzednia / następna plansza (fokus) |
| Miniatury | Enter | wybierz planszę |
| Miniatury | Alt+↑ / Alt+↓ | przenieś planszę (fokus zostaje na miniaturze) |
| Plansza | Tab, Enter | wybór bloku, fokus w inspektorze |
| Blok | Alt+↑ / Alt+↓ | przenieś blok |
| Globalnie | Ctrl/Cmd+Z, Ctrl+Shift+Z / Ctrl+Y | cofnij / ponów |
| Globalnie | Ctrl/Cmd+S | zapisz teraz |
| Podgląd | Esc | wróć do edycji |

Przeciąganie myszą (DnD miniatur) jest dodatkiem. Każda operacja ma przycisk.

## Zapis i ochrona pracy
1. Każda zmiana trafia na stos cofania. Edycje tego samego pola w ciągu 1,5 s łączą się w jeden krok.
2. Szkic zapisuje się natychmiast do `localStorage` pod kluczem `bstorm:draft:{user}:{dokument}`, z bazą, lockiem i ID szkicu.
   - Szkic jest czyszczony po wylogowaniu i na stronie logowania.
   - Viewer nie zapisuje szkicu.
3. **Autosave** zapisuje 1,2 s po ostatniej zmianie: `POST …/edytor/zapis {content, lock, draft}` z nagłówkiem `X-Bstorm-Nonce`.
   - Serwer działa w transakcji `FOR UPDATE` i porównuje `lock_version`.
   - Każdy zapis tworzy **nową, niezmienną rewizję** (origin `editor`).
4. Statusy: `dirty → saving → saved`. Przy błędzie sieci lub serwera status to **„Błąd zapisu”**, a ponowienie następuje z backoffem 2–30 s oraz po zdarzeniu `online`. **Status „Zapisano” pojawia się wyłącznie po odpowiedzi 200.**
5. **409 `document_changed`** (inna sesja zapisała wcześniej) otwiera dialog konfliktu ze scaleniem trójstronnym: baza = ostatnia wersja zapisana w tej sesji.
   - Jednostki scalania: tytuł, okładka, każda sekcja.
   - Zmiany rozłączne łączą się automatycznie.
   - Przy kolizji wybiera się wersję (moja / serwer) dla każdej jednostki.
   - „Połącz i zapisz” zapisuje wynik z lockiem serwera. Można też przyjąć wersję serwera w całości.
6. Wyjście ze strony (`beforeunload`) wysyła zapis `keepalive`, a `visibilitychange` zapisuje natychmiast.
   - Serwer zapamiętuje ID zapisanego szkicu.
   - Po powrocie szkic już zapisany jest odrzucany, więc nie powstaje fałszywy konflikt.
   - Szkic niezapisany zostaje przywrócony z komunikatem. Jeśli lock się nie zmienił, przywrócenie jest bezpośrednie. Jeśli się zmienił, przechodzi przez dialog konfliktu.
7. **Read-only** (viewer): status „Tylko odczyt”, pola wyłączone, brak akcji zapisu i AI, brak nonce w stronie. API mutacji zwraca 403.

## Historia i przywracanie
- „Historia i przywracanie” prowadzi do listy rewizji z pochodzeniem (Edytor plansz, AI, Przywrócenie rewizji, …) i do podglądu rewizji.
- **Przywróć** tworzy NOWĄ rewizję (origin `restore`) z treścią starej. Historia się nie zmienia.
  - Wymaga nonce i aktualnego lock: nieaktualny lock → 409, viewer → 403.

## AI na poziomie planszy
- Zakładka AI oferuje akcje **Rozbuduj / Skróć / Alternatywa / Generuj z Discovery** (rodzaj `page_edit`, AI_CONTRACT).
- Najpierw zapisują się niezapisane zmiany, potem zlecenie trafia do kolejki.
- Wynik to **zawsze propozycja z diffem** do decyzji: Akceptuj / Odrzuć. AI niczego nie publikuje ani nie zatwierdza.
- Akceptacja sprawdza `base_page_hash`. Jeśli plansza zmieniła się ręcznie od zlecenia, propozycja kończy się konfliktem i ręczna poprawka zostaje.
- Akceptacja wymaga też aktualnego lock edytora (inaczej 409).
- „Generuj z Discovery” korzysta z odpowiedzi Discovery projektu (`D…`). Bloki oparte tylko na nich mają basis `hypothesis`. Brak odpowiedzi → 422.
- **Zmiana wiedzy** pokazuje komunikat z sugerowanym zakresem: sekcje tego raportu i liczbę sekcji drugiego raportu, z linkami do propozycji sekcji. **Nic nie regeneruje się samo.**

## API (JSON, `/edytor/…`)
| Metoda | Ścieżka | Odpowiedź |
|---|---|---|
| GET | `stan` | lock, revision, content, warnings |
| POST | `zapis` | 200 saved/unchanged · 409 + `server` · 403 nonce/forbidden · 400 · 413 · 422 |
| POST | `ai` | 202 {run} |
| GET | `ai/{run}` | status, proposals (diff), 404 dla przebiegu innego dokumentu |
| POST | `decyzja` | accepted / rejected / 409 conflict lub document_changed |

## Tło (etap 12)
- **Tło tej planszy**: źródło („dziedziczone z: szablon/projekt/dokument” albo „własne tło tej planszy”) i nota kontrastu.
  - „Ustaw własne tło tej planszy” tworzy wyjątek: kolor, gradient (kąt, 2–4 punkty), obraz z biblioteki albo przesłany (upload do prywatnej biblioteki projektu), dopasowanie cover/contain, punkt ostrości X/Y, nakładka i kolor tekstu.
  - Obraz bez wybranego pliku pozostaje szkicem, więc nic nie jest zapisywane.
  - „Przywróć dziedziczenie” usuwa wyjątek.
- **Cały dokument**: szablon wizualny oraz sloty „Okładka i otwarcia sekcji” i „Plansze treści”.
  - „Zmień dla dokumentu…” otwiera szkic z **podglądem zakresu**: „zmieni się N z M plansz”, miniatury oznaczone „zmieni się”, wyjątki pozostają bez zmian, a plansza na żywo pokazuje szkic.
  - „Zastosuj do dokumentu” zapisuje zmianę jako nową rewizję; „Przywróć ustawienia projektu” ją cofa.
- **Stopka i numeracja**: marka, tekst stopki, numeracja `n / N` (dokument nadpisuje projekt i szablon).
- Miniatury pokazują tło planszy oraz oznaczenia „własne tło” i „zmieni się”.
- Przycisk **„Eksport PDF”** zapisuje niezapisane zmiany i przechodzi do eksportu. Link `?plansza={id}` (np. z listy przepełnień eksportu) zaznacza planszę.
- Przepełnienie planszy blokuje eksport PDF; alert ma przycisk „Podziel planszę”.

## Ograniczenia
- Scalanie konfliktu działa per sekcja, nie per blok.
- Keepalive ma limit około 60 KB. Większy dokument zostaje w szkicu i zapisuje się po powrocie.
- Obrazy są brane tylko z materiałów projektu.
- Tła, szablony i eksport PDF: sekcja „Tło (etap 12)” powyżej oraz `PDF_EXPORT_GUIDE.md`.
