# ADR-002 — Transport Discovery ↔ FigJam

Status: accepted, **zaimplementowane w etapie 07** (kontrakt i plugin przetestowane lokalnie, fixture) · live: **not_verified / blocked** · Data: 2026-11-09, aktualizacja 2026-11-10

Implementacja: `FIGJAM_CONNECTOR.md` (schemat `resources/figjam/discovery-exchange.v1.schema.json`, plugin `connectors/figjam/`). Prototyp z `prototypes/figjam/` pozostaje jako dowód decyzji; obowiązuje schemat z `resources/figjam/`.

## Decyzja
Bazowy transport: **plugin FigJam uruchamiany przez operatora + plik JSON** `brainstormer.discovery-exchange` v1 (`prototypes/figjam/discovery-exchange.schema.json`).

- App → FigJam: aplikacja eksportuje sesję (project/session UUID, pytania z UUID i wersją). Plugin (UI iframe, `<input type=file>`) tworzy sticky `figma.createSticky()` i zapisuje UUID w `node.setPluginData('bstorm', …)`; odpowiedzi to sticky w sekcji pytania.
- FigJam → App: plugin zbiera sticky z wybranej sekcji/sesji (nie cały board), zapisuje JSON `figjam_to_app` z `file_key`, node IDs, `answer_id` (z pluginData, `null` dla nowych) i `base_version`; operator pobiera plik i importuje w aplikacji z preview.
- Import: walidacja schematu → zakres (project/session) → znane question UUID → mapowanie `node_id ↔ answer UUID` (tabela `figjam_node_map`) → wynik created/updated/unchanged/conflicts/missing_on_board. Reimport = no-op. Obustronna edycja = konflikt z wyborem. Usunięty node = `missing_on_board`, bez usuwania odpowiedzi. Treść jest daną (escapowana przy renderze), nigdy instrukcją.
- Tryb API (plugin → `brainstormer/v1`) opcjonalny i późniejszy: wymaga `networkAccess.allowedDomains` w manifeście, a localhost nie jest osiągalny z chmury/produkcyjnego pluginu bez tunelu — dlatego plik jest wymagany jako baza. REST Figma traktujemy jako **read-only** (odczyt węzłów pliku); nie obiecujemy zapisu canvasu przez REST.

## Dowody
- `roundtrip_trial.py` (fixture): 13/13 PASS — schemat w obu kierunkach, mapowanie question/answer UUID↔node, reimport no-op, update z wersją, konflikt bez nadpisania + rozstrzygnięcie, usunięty node, odrzucenie obcego question_id i project_id, odrzucenie złego payloadu (UUID, długość, nieznane pola), treść `<script>` zachowana jako tekst. Wyniki: `prototypes/figjam/trial-results.json`.
- Figma MCP `whoami`: uwierzytelnione konto z zespołem FigJam (starter). Bez odczytu/zapisu boardów.
- Zachowanie Plugin API (createSticky, setPluginData, ograniczenia sieci) opisane na podstawie dokumentacji — **nie zweryfikowane live** w tym etapie.

## Blocker live
| Brak | Wpływ | Właściciel | Wznowienie |
|---|---|---|---|
| Testowy board FigJam (file_key) wskazany przez operatora + zgoda na zapis sticky | 07 live round-trip NOT_VERIFIED | operator | Podać link do pustego test boardu i potwierdzić zgodę na tworzenie/odczyt sticky w nim |
| Rejestracja pluginu deweloperskiego (manifest, Figma desktop) | uruchomienie pluginu | operator | Plugin gotowy w `connectors/figjam/` (etap 07); import `manifest.json` w Figma desktop → Plugins → Development wykonuje operator |

Niezależne części (06 Discovery w aplikacji, import pliku fixture) nie są blokowane.
