# PROGRESS

Specyfikacja (MASTER, ROADMAP i pozostałe) jest w Christie; w repo są artefakty wykonania.

| ID | Etap | Status | Raport |
|---|---|---|---|
| 00 | Audyt, architektura i próby techniczne | done (local); live FigJam not_verified, AI not_configured | reports/STAGE-00.md, .json |
| 01 | Fundament aplikacji i trwały postęp | done (local) | reports/STAGE-01.md, .json |
| 02 | Design system i workspace | done (local) | reports/STAGE-02.md, .json; UI_REFERENCE.md, ui-reference/ |
| 03 | Projekty i materiały klienta | done (local) | reports/STAGE-03.md, .json; SOURCE_INGESTION.md, ADR-004, ui-reference/stage03/ |
| 04 | Wspólna baza wiedzy i wersjonowanie | done (local) | reports/STAGE-04.md, .json; KNOWLEDGE_SCHEMA.md, ui-reference/stage04/ |
| 05 | Silnik generowania AI | done (local); live AI not_configured | reports/STAGE-05.md, .json; AI_CONTRACT.md, ui-reference/stage05/ |
| 06 | Discovery Studio | done (local); live AI not_configured, FigJam w etapie 07 | reports/STAGE-06.md, .json; DISCOVERY_SCHEMA.md, ui-reference/stage06/ |
| 07 | Dwukierunkowa wymiana Discovery z FigJam | done (local, fixture); live FigJam blocked (board + import pluginu przez operatora) | reports/STAGE-07.md, .json; FIGJAM_CONNECTOR.md, resources/figjam/discovery-exchange.v1.schema.json, connectors/figjam/, ui-reference/stage07/ |
| 08 | Synteza Discovery i przegląd wiedzy | done (local); live: FigJam blocked (z 07), AI not_configured — etap działa bez live | reports/STAGE-08.md, .json; SYNTHESIS.md, ui-reference/stage08/ |
| 09 | Generator UX Strategy | done (local); live: AI not_configured (fixture), FigJam blocked (z 07) — raport UX działa bez live | reports/STAGE-09.md, .json; UX_TEMPLATE.md, ui-reference/stage09/ |
| 10 | Generator Marketing Strategy | done (local); live: AI not_configured (fixture), FigJam blocked (z 07) — raport marketingowy działa bez live i bez raportu UX | reports/STAGE-10.md, .json; MARKETING_TEMPLATE.md, ui-reference/stage10/ |
| 11 | Edytor plansz, autosave i historia | done (local); live: AI not_configured (fixture), FigJam blocked (z 07) — edytor działa bez live | reports/STAGE-11.md, .json; EDITOR_GUIDE.md, ui-reference/stage11/ |
| 12 | Szablony, personalizacja teł i eksport PDF | done (local); live: AI not_configured (fixture), FigJam blocked (z 07) — eksport PDF lokalny (ADR-003), bez sieci | reports/STAGE-12.md, .json; PDF_EXPORT_GUIDE.md, samples/stage12/, ui-reference/stage12/ |
| 13 | QA, stabilizacja i przekazanie | done (local); live: AI not_configured, FigJam blocked (z 07) — gotowość live NOT_VERIFIED | reports/STAGE-13.md, .json; RELEASE_READINESS.md, OPERATIONS.md, USER_GUIDE.md, samples/stage13/ |

Panel w aplikacji: `http://brainstormer.local/brainstormer/postep` (stan z importu raportów przez operatora).

Roadmapa zakończona lokalnie (etapy 00–13 done). Gotowość live wymaga działań operatora: konfiguracja AI live (AI_CONTRACT §2, `wp bstorm ai contract`) oraz realny round-trip FigJam (FIGJAM_CONNECTOR.md › Akceptacja live) — szczegóły i właściciele w RELEASE_READINESS.md §3.
