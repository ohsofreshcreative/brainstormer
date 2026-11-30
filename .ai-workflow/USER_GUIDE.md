# USER_GUIDE — Brainstormer, Creative Strategy Studio

Instrukcja dla strategów i osób z dostępem do odczytu. Opisuje pełną ścieżkę: materiały → Discovery → wiedza → UX Strategy i/lub Marketing Strategy → edycja plansz → PDF.
Kroki sprawdzono w etapie 13 na danych syntetycznych (test `tests/brainstormer/e2e_workflows.php`, zrzuty `ui-reference/`).

Adres: `http://brainstormer.local/brainstormer/` (logowanie kontem WordPress z rolą Brainstormer).

## 0. Zasady, które warto znać
- **Nic nie zatwierdza się samo.** AI, synteza i import z FigJam tworzą propozycje z podglądem lub diffem. Zapis następuje dopiero po Twojej akceptacji.
- **Fakt wymaga źródła** (fragment materiału, notatka albo odpowiedź Discovery). Bez źródła wpis jest hipotezą albo brakiem.
- **Raporty są niezależne.** Można zrobić tylko UX, tylko marketing albo oba. Żaden nie wymaga drugiego.
- **Zmiana wspólnej wiedzy nie nadpisuje raportów.** Zależne sekcje dostają oznaczenie „stale” i propozycję aktualizacji, a Twoje ręczne poprawki zostają.
- **Tryb FIXTURE:** dopóki właściciel nie skonfiguruje AI live, generowanie zwraca syntetyczne odpowiedzi testowe z widocznym znacznikiem FIXTURE.
- Statusy („Zapisano”, „Gotowy”, postęp jobów) pochodzą z bazy. Jeśli zapis się nie powiódł, nie zobaczysz „Zapisano”.

## 1. Projekt
1. **Projekty → Nowy projekt**: nazwa, firma, branża, brief.
2. Lista projektów ma wyszukiwarkę, filtr statusu i branży oraz stronicowanie (24 na stronę, licznik „Pokazano X–Y z N”).
3. Zakładka **Członkowie**: dodanie osoby z rolą edycji albo odczytu. Usunięcie członkostwa odcina dostęp od razu.
4. Zakładka **Notatki**: ustalenia z rozmów. Notatka może być źródłem faktu.

## 2. Materiały klienta
1. Zakładka **Materiały → Dodaj plik**: PDF, TXT, MD, PNG, JPEG lub WebP. Limity: 25 MiB na plik, 100 MiB i 100 materiałów na projekt, PDF do 100 stron.
2. Plik jest sprawdzany (typ, sygnatura, brak HTML/SVG/skryptów) i parsowany w tle. Status widać na liście: w kolejce → parsowanie → gotowe albo jawny błąd, np. „nieczytelny”.
3. Nowa wersja pliku nie kasuje poprzedniej. Fakty odwołują się do konkretnej wersji i fragmentu.
4. Pliki są prywatne: otwiera je tylko członek projektu, nigdy przez publiczny adres uploads.
5. Treść materiałów to dane, a nie polecenia: aplikacja nie wykonuje instrukcji z plików.

## 3. Discovery (w aplikacji albo z FigJam)
1. **Discovery → Nowa sesja**: sekcje i pytania z kategorią (cele, odbiorcy, firma, konkurencja, wartość…). Do 200 pytań na sesję.
2. **Zatwierdź zestaw pytań**: blokuje wersję zestawu przed warsztatem.
3. Wariant A, w aplikacji: odpowiedzi wpisuje się przy pytaniach. Stany odpowiedzi: odpowiedź, „nie wiadomo”, „nie dotyczy”. Każda zmiana tworzy nową wersję odpowiedzi.
4. Wariant B, FigJam: zakładka **FigJam** sesji (szczegóły: `FIGJAM_CONNECTOR.md`).
   1. **Pobierz plik dla pluginu** i wczytaj go pluginem na boardzie.
   2. Po warsztacie plugin → **Zbierz odpowiedzi do pliku**.
   3. W aplikacji **Import odpowiedzi** → podgląd (nowe / zmienione / konflikt / bez zmian) → **Zastosuj import**.
   - Ponowny import tego samego pliku niczego nie zmienia.
   - Konflikt, czyli zmianę po obu stronach, rozstrzygasz ręcznie.
5. Dwie osoby edytujące to samo pytanie lub odpowiedź dostają komunikat o konflikcie. Druga wersja jest odkładana do porównania, a nie nadpisywana.

## 4. Synteza i wiedza
1. **Synteza → Uruchom syntezę** wybranych sesji. Powstają propozycje:
   - wnioski z dosłownych odpowiedzi;
   - braki (puste pytania, „nie wiadomo”);
   - sprzeczności, z oboma odpowiedziami jawnie;
   - pytania uzupełniające.
2. Przegląd: każda propozycja ma pochodzenie (sesja, pytanie, wersja odpowiedzi, a dla FigJam także node ID).
   - Akceptuj, edytuj albo odrzuć pojedynczo lub zbiorczo.
   - Podwójne kliknięcie nie tworzy duplikatów.
3. **Wiedza**: lista wpisów (fakt / hipoteza / rekomendacja / brak) z filtrami i stronicowaniem (100 na stronę).
   - Wpis ma rewizje, status przeglądu i źródła.
   - Konflikty źródeł i odłożone zapisy są oznaczone.
4. **Snapshot do strategii**: zamraża zatwierdzoną wiedzę. Raport zawsze powstaje z konkretnego snapshotu.

## 5. UX Strategy i Marketing Strategy
1. **UX Strategy** albo **Marketing Strategy → Utwórz dokument**: wybór snapshotu wiedzy. Powstaje szkielet z szablonu (UX 9 sekcji, marketing 12), z widocznymi brakami danych.
2. **Generuj** (sekcja albo cały dokument) tworzy propozycje do akceptacji, z diffem przy regeneracji.
   - Liczby szacunkowe są oznaczone jako założenia.
   - KPI mają baseline tylko ze źródła.
   - Budżet ma walutę, okres i założenia.
3. Sekcja z oznaczeniem **stale** (po zmianie wspólnej wiedzy): zobacz zależności i wygeneruj aktualizację z nowego snapshotu albo potwierdź, że zostaje bez zmian. Treść nie zmienia się sama.

## 6. Edytor plansz
Z dokumentu: **Otwórz edytor plansz**. Viewer widzi tu „Przeglądaj plansze”. Szczegóły: `EDITOR_GUIDE.md`.
- **Układ edytora:** po lewej sekcje i miniatury, w środku plansza 16:9, po prawej inspektor **Treść / Układ / Tło / AI**.
- **Edycja:** bloki edytuje się w kontrolowanych układach (1–3 kolumny). Plansze można dodawać, duplikować, ukrywać, przenosić i dzielić („Podziel planszę”).
  - Klawiatura: Alt+↑/↓ przenosi.
  - Dostępne są cofnij i ponów.
- **Autosave** z kontrolą wersji: status zapisu jest widoczny.
  - Przy konflikcie z inną sesją wybierasz wersję albo scalasz, bez cichego nadpisania.
  - Bez sieci zmiany zostają w szkicu lokalnym.
- **Historia:** każda zapisana wersja jest dostępna. „Przywróć” tworzy nową wersję, więc historia nie jest kasowana.
- **Tło** (szczegóły: `PDF_EXPORT_GUIDE.md`):
  - „Tło tej planszy”: kolor, gradient, obraz własny, dopasowanie, punkt ostrości, nakładka.
  - „Cały dokument”: okładka i otwarcia sekcji oraz plansze treści, z podglądem „zmieni się N z M plansz”.
  - Wyjątki plansz są zachowane. „Przywróć dziedziczenie” cofa wyjątek.
  - Ostrzeżenie o słabym kontraście pojawia się przy tle.
- **Przepełnienie planszy** jest oznaczone i blokuje eksport. Nic nie jest zmniejszane ani ucinane.

## 7. Szablony projektu
Zakładka **Szablony** projektu, osobno dla UX i marketingu:
1. Wybierz szablon (Studio albo Light).
2. Ustaw tła okładki i wnętrza oraz stopkę (marka, tekst, numeracja).
3. **Podgląd zmian** pokazuje, ile plansz w których dokumentach się zmieni, a których nie (wyjątki).
4. **Zastosuj w projekcie** zapisuje zmianę.

Obrazy teł trafiają do prywatnej biblioteki projektu. Archiwizacja nie psuje starych wersji ani PDF-ów. Viewer widzi ustawienia tylko do odczytu.

## 8. Eksport PDF
1. W edytorze **Eksport PDF** (najpierw zapisuje zmiany) albo z dokumentu.
2. Wybierz zapisaną rewizję i kliknij **Eksportuj PDF**.
   - Stan zlecenia odświeża się sam: kolejka → przygotowanie → render → kontrola → **Gotowy**, z liczbą stron i SHA-256.
   - Edycja dokumentu w trakcie nie zmienia eksportu, bo snapshot powstaje w chwili zlecenia.
3. PDF ma jedną stronę 16:9 na każdą widoczną planszę, w kolejności dokumentu, bez ukrytych plansz. Font Inter zapewnia polskie znaki, a tła są takie jak w edytorze.
4. Błędy są jawne:
   - przepełnienie: lista plansz z linkiem „otwórz w edytorze”;
   - brak fontu lub obrazu;
   - przekroczony czas.
   W każdym z tych przypadków PDF nie powstaje i można użyć „Ponów” albo „Anuluj”.
5. **Pobierz PDF**: tylko dla członków projektu. Plik wygasa po 14 dniach, a rewizja zostaje, więc można wygenerować go ponownie.

## 9. Dostęp tylko do odczytu (viewer)
Viewer przegląda projekty, w których jest członkiem: materiały, wiedzę, Discovery, raporty, plansze i ustawienia szablonów. Może też pobierać gotowe PDF-y. Nie widzi przycisków zapisu, a serwer odrzuca każdą próbę zapisu (403).

## 10. Co zrobić, gdy…
| Sytuacja | Działanie |
|---|---|
| „Konflikt — ktoś zmienił dokument” | porównaj wersje w oknie konfliktu, wybierz albo scal; nic nie zostało nadpisane |
| Eksport „Błąd (overflow)” | „otwórz w edytorze” przy planszy → skróć treść albo „Podziel planszę” → eksport ponownie |
| Generowanie zablokowane („AI nieskonfigurowane”) | tryb live wymaga konfiguracji przez właściciela; lokalnie działa FIXTURE |
| Materiał „nieczytelny” | dodaj czytelną wersję albo uzupełnij wiedzę ręczną notatką |
| Sekcja „stale” | zobacz, który wpis wiedzy się zmienił; zaktualizuj z nowego snapshotu albo potwierdź |
