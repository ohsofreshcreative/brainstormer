# Konektor FigJam (etap 07)

Status: **zaimplementowany i przetestowany lokalnie (fixture)** · live: **blocked / not_verified** · Data: 2026-11-10
Decyzja: ADR-002 (plugin FigJam uruchamiany przez operatora + plik JSON). Transport sieciowy nie istnieje.

## Co to jest

| Element | Miejsce | Rola |
|---|---|---|
| Schemat wymiany v1 | `resources/figjam/discovery-exchange.v1.schema.json` | JSON Schema 2020-12, dwie gałęzie (`oneOf`): `app_to_figjam`, `figjam_to_app` |
| Plugin FigJam (prywatny, deweloperski) | `connectors/figjam/` (`manifest.json`, `code.js`, `ui.html`) | tworzy i aktualizuje karteczki sesji na boardzie, zbiera odpowiedzi do pliku |
| Strona aplikacji | `app/Brainstormer/Figjam/*`, `FigjamController`, widoki `discovery/figjam*.blade.php` | eksport pliku, import → podgląd → zastosowanie, mapa node'ów, historia |
| Migracja | `0006_figjam` | `wp_bstorm_figjam_bindings`, `…_node_map`, `…_batches`, kolumna `discovery_answers.import_batch_id` |

FigJam jest opcjonalny. Discovery działa w całości w aplikacji, a FigJam nie jest backendem raportów:
po imporcie źródłem prawdy są odpowiedzi w aplikacji (wersjonowane, ze źródłem „Import z FigJam”).

## Instalacja pluginu (operator, jednorazowo)

1. Zainstaluj Figma **desktop**. Pluginów deweloperskich nie da się importować w przeglądarce.
2. Otwórz testowy board FigJam, a w nim menu **Plugins → Development → Import plugin from manifest…**.
3. Wskaż `connectors/figjam/manifest.json` z tego repozytorium.
4. Plugin „Brainstormer Discovery (prywatny)” pojawi się w **Plugins → Development**.

Manifest: `editorType: ["figjam"]`, `documentAccess: "dynamic-page"`, `networkAccess.allowedDomains: ["none"]`
(plugin nie ma dostępu do sieci). Ustawia też `enablePrivatePluginApi: true`, żeby odczytać `figma.fileKey`. Ta flaga działa
tylko dla pluginów prywatnych i deweloperskich. Bez niej UI poprosi o ręczne wpisanie klucza boardu.
Nie są potrzebne tokeny, konto API ani konfiguracja w aplikacji.

## Przebieg pracy

1. **Aplikacja:** Discovery → sesja → zakładka **FigJam**. Wymagany jest zatwierdzony zestaw pytań.
   - Opcjonalnie wpisz klucz boardu, czyli fragment adresu po `/board/`.
   - Kliknij **Pobierz plik dla pluginu**. Powstaje plik `brainstormer-figjam-XXXXXXXX.json` (`app_to_figjam`).
   - Klucz boardu przy kolejnym eksporcie sprawia, że plik zawiera znane node ID z mapy.
2. **FigJam:** uruchom plugin i wczytaj plik.
   - Plugin waliduje plik i pokazuje podgląd: ile node'ów utworzy, zaktualizuje i pozostawi, oraz listę konfliktów i braków.
   - **Zastosuj na tym boardzie** tworzy sekcję FigJam na każdą sekcję Discovery, a w niej parę karteczek: pytanie i odpowiedź.
   - Karteczka odpowiedzi jest zielona i pusta albo zawiera bieżącą odpowiedź z aplikacji.
3. **Warsztat:** uczestnicy wpisują odpowiedzi w karteczkach odpowiedzi.
4. **FigJam:** plugin → **Zbierz odpowiedzi do pliku** → wybór sesji ze strony → pobranie pliku `figjam_to_app`.
   Plik ma nowy `batch_id`. Jeśli pobieranie jest zablokowane, użyj „Kopiuj JSON”.
5. **Aplikacja:** zakładka FigJam → **Import odpowiedzi** (upload albo wklejenie).
   - Najpierw widzisz podgląd: nowe / zmienione / konflikt / bez zmian, zmiany treści pytań, ostrzeżenia i flagi treści.
   - **Zastosuj import** zapisuje zmiany po decyzjach.

## Zasady wymiany (co gwarantuje kod)

### Tożsamość i zakres
- Każdy obiekt na boardzie ma `pluginData` `bstorm` z polami:
  - `{v, project_id, session_id, kind: section|question|answer, uuid, version, base_version, synced_text, set_version, batch_id}`.
- Plugin dotyka wyłącznie node'ów z tym kluczem i tej samej sesji. Obce node'y są pomijane i liczone.
  Node'y innej sesji lub bez `pluginData` pozostają nietknięte.
- Node'y odnajdywane są po UUID z `pluginData`, nie po pozycji. Dzięki temu ponowne uruchomienie lub wznowienie po awarii
  nie tworzy duplikatów: każdy node powstaje od razu z `pluginData`.
- Skopiowana karteczka (Figma kopiuje `pluginData`) jest raportowana jako duplikat i pomijana.
  Pierwszeństwo ma node wskazany przez mapę aplikacji.

### Eksport na board (plugin)
- **Board bez zmian, aplikacja zmieniła treść** → aktualizacja.
- **Edycja na boardzie, aplikacja bez zmian** → edycja zostaje, a import ją przeniesie.
- **Zmiana po obu stronach** → konflikt. Board nie jest nadpisywany bez zaznaczenia konkretnej karteczki przez operatora.
- **Node znany aplikacji, którego nie ma na boardzie** → `missing`. Nie jest odtwarzany bez opcji „Odtwórz brakujące”.
- **Node pluginu spoza pliku** → raportowany jako „poza plikiem”. Plugin **nigdy nie usuwa** node'ów: w kodzie nie ma `remove()`.

### Import (aplikacja)
- Cały plik jest odrzucany (422 lub 409, nic nie jest zapisywane), gdy:
  - przekracza 2 MiB albo nie jest poprawnym JSON;
  - ma inny `schema`, `schema_version` ≠ 1 albo `direction` ≠ `figjam_to_app`;
  - zawiera pole spoza schematu albo błędny format UUID / node ID / klucza / daty;
  - należy do innego projektu lub innej sesji;
  - zawiera pytanie spoza sesji;
  - powtarza pytanie lub node;
  - ma `batch_id` użyty wcześniej z inną treścią (409).
- Klasyfikacja odpowiedzi (porównanie treści po normalizacji białych znaków):

  | Status | Warunek |
  |---|---|
  | `new` / `changed` | aplikacja bez zmian od `base_version` z boardu |
  | `unchanged` | treść równa bieżącej albo bazowej |
  | `conflict` | aplikacja zmieniona po eksporcie i board ≠ baza; wymaga wyboru „aplikacja” / „board” |

  Jeśli bieżąca wersja w aplikacji pochodzi z tej samej karteczki (wcześniejszy import), traktowana jest jako baza.
  Kolejna edycja tej karteczki to wtedy zmiana, a nie fałszywy konflikt.
- Pytanie zmienione na boardzie (`changed` lub `conflict`) zawsze wymaga decyzji. Wybór „board” tworzy nową wersję pytania
  z notatką batcha.
- Ostrzeżenia nie zmieniają danych:
  - `missing_on_board`: wpis mapy dostaje status `missing` i nie jest kasowany;
  - `answer_cleared`: pusta karteczka nie kasuje odpowiedzi w aplikacji;
  - `no_answer_slot`, `not_on_board` (eksport częściowy), `question_deleted` (pozycja pominięta), `question_cleared`, `set_changed`.
- Idempotencja:
  - `UNIQUE(session_id, direction, uuid)` na batchach; ten sam batch po zastosowaniu → no-op;
  - plan jest liczony z treści, więc nowy batch z tą samą treścią daje „bez zmian”;
  - zastosowanie wymaga `plan_hash` z podglądu; zmiana w aplikacji po podglądzie → 409 `preview_stale` i przeliczenie;
  - równoległe zastosowanie → 409 `apply_in_progress`;
  - zastosowanie przerwane w stanie `applying` można przejąć po 10 minutach bez duplikatów.
- Każdy zapis odpowiedzi to nowa wersja ze źródłem `figjam`, `import_batch_id` i notatką `FigJam <klucz> · node <id>`.
  Historia wersji pozostaje pełna.

### Treść z boardu = dane
- Tekst karteczek jest czyszczony do zwykłego tekstu: bez znaczników HTML, znaków sterujących i nadmiaru pustych linii.
  Jest zapisywany wyłącznie jako treść odpowiedzi lub pytania.
- Treść wyglądająca na instrukcję lub kod (prompt injection, `<script>`, SQL, `eval`) dostaje flagę w podglądzie.
  Nic z niej nie jest wykonywane ani przekazywane jako polecenie.
- UI pluginu wyświetla dane z pliku i boardu tylko przez `textContent`.
- UI aplikacji używa escapowania Blade `{{ }}`. Pobranie pliku ma nagłówki:
  - `attachment`, `Cache-Control: no-store`, `nosniff`, `CSP: sandbox`, `X-Bstorm-Sha256`.

### Uprawnienia
- Odczyt (zakładka, podgląd, pobranie eksportu): członek projektu. Zapis (eksport, import, zastosowanie): edytor + nonce.
- Viewer widzi historię i podgląd bez formularzy. Sesja lub batch spoza projektu → 404.
- Audyt: `figjam.export`, `figjam.export_download`, `figjam.import_preview`, `figjam.import_rejected`, `figjam.import_apply`.

## Testy (lokalne, bez Figmy)

| Test | Co pokrywa |
|---|---|
| `figjam_integration.php` (39) | kontrakt po stronie aplikacji: odrzucenia, nowe odpowiedzi, idempotencja, `batch_mismatch`, złośliwy tekst, zmiana pytania, konflikt po obu stronach, nieaktualny podgląd, usunięte node'y, pusta karteczka, eksport częściowy i wznowienie, przejęcie przerwanego zastosowania, pytanie usunięte w aplikacji, audyt |
| `figjam_connector.mjs` (36) | rdzeń pluginu na boardzie w pamięci: walidacja pliku, obce node'y, awaria po 4 node'ach i wznowienie bez duplikatów, ochrona edycji uczestników, konflikt i nadpisanie za zgodą, `missing` i odtworzenie za zgodą, duplikaty, sieroty, collect (limity, `base_version`), statyczne kontrole UI i manifestu; plus round-trip fixture z aplikacją |
| `figjam_contract.py` (27) | ten sam werdykt `jsonschema` (Draft 2020-12) i walidatora PHP na plikach z round-tripu i 22 mutacjach |
| `http_figjam.sh` (31) | trasy, CSRF, nagłówki pobrania, upload multipart i wklejenie, podgląd bez zapisu, `plan_hash`, konflikt i decyzja, odrzucenia, viewer, IDOR, 405 |
| `ui_stage07.mjs` (36) | headless: zakładka, eksport → pobranie, import → podgląd → zastosowanie z klawiatury, konflikt (required, radio z klawiatury), odrzucenie (`role=alert`), 4 szerokości, zoom 200%, kontrast, viewer, ekran pluginu z niezaufanym tekstem |

Wszystkie powyższe testy są **fixture**. Figma Plugin API zastępuje w nich adapter w pamięci. Nie potwierdzają one
zachowania prawdziwego FigJam (`createSticky`, `createSection`, ładowanie fontów, `findAllWithCriteria`, `fileKey`, pobieranie
pliku z iframe UI).

## Akceptacja live — blocker

Wymaga działania operatora, a tego etap nie robi samodzielnie:
1. testowy board FigJam (link) i zgoda na zapis karteczek na tym boardzie;
2. import pluginu w Figma desktop według instrukcji powyżej.

Scenariusz do wykonania:
1. Eksport sesji testowej.
2. Plugin: podgląd → zastosowanie.
3. Wpisanie odpowiedzi na boardzie, w tym edycja karteczki pytania.
4. Zebranie odpowiedzi → import w aplikacji → podgląd → zapis.
5. Ponowny eksport z kluczem boardu → 0 duplikatów.
6. Skopiowanie i usunięcie karteczki → ostrzeżenia bez utraty danych.

Dowody: screenshoty boardu i aplikacji, oba pliki JSON (bez danych klienta), wersja Figma desktop.
Do tego czasu live ma status `blocked / not_verified`. Agent nie zapisuje do FigJam przez MCP ani API:
zapis wymaga świadomej decyzji operatora.

## Ograniczenia i znane ryzyka
- Plugin działa na bieżącej stronie (`dynamic-page`). Sesja rozłożona na kilka stron nie jest obsługiwana.
- Kolor karteczki odpowiedzi ustawiany przez `fills` jest tylko wskazówką. Błąd ustawienia jest ignorowany.
- Układ nowych karteczek to prosta siatka w sekcji. Elementy przesunięte ręcznie nie są przestawiane.
- Plugin porównuje treść po zdjęciu znaczników i normalizacji białych znaków, czyli lżej niż czyszczenie w aplikacji.
  W skrajnych przypadkach różnica może dać „sync” zamiast „keep”. Bez utraty danych: decyzja i tak zapada przy imporcie.
