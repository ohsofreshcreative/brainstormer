# DATA_MODEL (stan po etapie 11)

Prefiks: `{$wpdb->prefix}bstorm_` (lokalnie `wp_bstorm_`). InnoDB, kolacja WP. Migracje addytywne w `app/Brainstormer/Database/Migrations`, ledger `wp_bstorm_migrations`, opcja `bstorm_schema_version`.

| Tabela | Cel | Klucze / indeksy |
|---|---|---|
| `migrations` | ledger migracji | PK id, UNIQUE migration |
| `projects` | projekt (uuid, name, company, industry, brief, status active/archived, created_by, updated_by, lock_version) | PK id, UNIQUE uuid, KEY status, KEY industry (0002), KEY status_updated (status, updated_at, id) (0010 — lista stronicowana) |
| `project_members` | członkostwo: owner/editor/viewer | UNIQUE (project_id, user_id), KEY user_id |
| `stage_progress` | trwały stan etapów 00–13 (status, raport, sha256, kryteria, testy, blokery, błędy walidacji, import) | PK stage_id, KEY position, KEY status |
| `stage_report_imports` | historia importów raportów (audyt) | KEY (stage_id, imported_at) |
| `activity_events` | rejestr audytu kto/co/kiedy (project_id nullable; object_id = UUID jako tekst) | KEY (project_id, created_at), KEY action |
| `project_notes` (0002) | notatki projektu (title, body, lock_version, soft delete) | UNIQUE uuid, KEY (project_id, updated_at) |
| `sources` (0002) | materiał klienta (title, kind pdf/text/image, status active/deleted, current_version_id, ai_allowed=0) | UNIQUE uuid, KEY (project_id, status), KEY project_status_updated (project_id, status, updated_at, id) (0010) |
| `source_versions` (0002) | wersja pliku (original_name bezpieczna, mime, size, sha256, storage_key, parse_status, parse_detail JSON, page_count, wymiary, purged_at) | UNIQUE uuid, UNIQUE (source_id, version_no), KEY (project_id, parse_status) |
| `source_chunks` (0002) | tekst z lokalizacją (page, fragment_index, locator JSON, text, char_count) | UNIQUE (source_version_id, page, fragment_index), KEY project_id |
| `source_references` (0002) | użycia materiału przez wiedzę/raporty — blokują usunięcie | KEY source_id, KEY project_id |
| `jobs` (0002) | trwała kolejka (type, idempotency_key, status, attempts/max, available_at, lease_until, heartbeat, błąd) | UNIQUE uuid, UNIQUE (project_id, idempotency_key), KEY (status, available_at), KEY (project_id, status) |
| `knowledge_items` (0003) | wpis wiedzy: kategoria, origin, current/approved_revision_id, revision_count, lock_version | UNIQUE uuid, KEY (project_id, category) |
| `knowledge_revisions` (0003) | niemutowalna rewizja: typ fact/hypothesis/recommendation/gap, kategoria, tytuł, treść, confidence, evidence sourced/none, status review/approved/rejected, przegląd | UNIQUE uuid, UNIQUE (item_id, revision_no), KEY (project_id, status) |
| `knowledge_source_refs` (0003, 0007) | referencja rewizji: fragment (source_version_id+page+fragment_index, lokator, cytat), notatka, a od 0007 wersja odpowiedzi Discovery (`answer_id`, lokator JSON: sesja, pytanie, wersja, źródło, node FigJam) albo pytanie Discovery (`question_id` — wskazanie braku, nie evidence) | KEY revision_id, KEY (project_id, source_id), KEY note_id |
| `knowledge_pending_edits` (0003) | zapis odłożony po konflikcie edycji (payload, wersja bazowa, decyzja applied/discarded) | UNIQUE uuid, KEY (project_id, item_id) |
| `knowledge_snapshots` / `knowledge_snapshot_items` (0003, 0007) | rewizja projektu: pary wpis → zatwierdzona rewizja, SHA-256; od 0007 `purpose` general/strategy, `synthesis_run_id`, `extras` (przypięta lista braków, pytań uzupełniających i sprzeczności `brainstormer.strategy_snapshot.v1`) + `extras_hash` SHA-256 | UNIQUE uuid; PK (snapshot_id, item_id) |
| `knowledge_conflicts` (0003) | konflikt źródeł: wpisy A/B + rewizje z chwili zgłoszenia, rozstrzygnięcie keep_a/keep_b/keep_both | UNIQUE uuid, KEY (project_id, status) |
| `knowledge_dependencies` (0003) | wpis → sekcja raportu (target_type/target_id, ux/marketing; od 09: `ux_section`, od 10: `marketing_section` (`{typ}_section`) + `{doc_uuid}:{section_key}`, based_on_revision_id = rewizja ze snapshotu sekcji) | UNIQUE (item_id, target_type, target_id) |
| `knowledge_change_events` (0003) | zmiana zatwierdzonej rewizji: approved/withdrawn | UNIQUE uuid, KEY (project_id, item_id) |
| `stale_marks` (0003) | zdarzenie × zależna sekcja: open/acknowledged (nie zmienia treści sekcji) | UNIQUE (event_id, target_type, target_id) |
| `generation_runs` (0004) | przebieg generowania: kind, tryb fixture/live, dostawca, model, prompt_id/version/hash, schema_version, snapshot_id, kontekst + metadane, input_hash, status, checkpoint surowej odpowiedzi, tokeny, koszt µUSD, błąd | UNIQUE uuid, UNIQUE (project_id, request_key), KEY (project_id, status), KEY (project_id, created_at) |
| `generation_proposals` (0004) | propozycja: kind, tryb, cel (knowledge_new/knowledge_item/discovery_question/section_*), base_revision_id, payload, refs, evidence, flags, status pending/accepted/rejected/conflict, decyzja | UNIQUE uuid, UNIQUE (run_id, position), KEY (project_id, status) |
| `ai_calls` (0004) | prywatne metadane wywołań: próba, tryb, dostawca, model, prompt, outcome, HTTP, tokeny, koszt, latencja — bez treści i sekretów | KEY run_id, KEY (mode, created_at), KEY (project_id, created_at) |
| `discovery_sessions` (0005) | sesja warsztatu: title, goal, scope, agenda, status draft/approved/completed, set_version, approved_set_version + approved_by/at, lock_version, source_session_id, copied_answers, soft delete | UNIQUE uuid, KEY (project_id, status), KEY (project_id, updated_at) |
| `discovery_sections` (0005) | sekcja sesji: title, position, source_section_id, soft delete | UNIQUE uuid, KEY (session_id, position), KEY project_id |
| `discovery_questions` (0005) | pytanie: stabilne uuid, section_id, position, category (obszar wiedzy), text, help, origin manual/suggested/ai/ai_fixture/copy, proposal_id, selected, version, lock_version, source_question_id, status active/deleted | UNIQUE uuid, KEY (session_id, status, section_id, position), KEY (project_id, category) |
| `discovery_question_versions` (0005) | niemutowalna wersja treści pytania (category, text, help, change_note, autor) | UNIQUE (question_id, version_no), KEY project_id |
| `discovery_answers` (0005, 0006) | niemutowalna wersja odpowiedzi: state empty/answered/unknown/not_applicable, text, source workshop/client/internal/copy/figjam, source_note, question_version, copied_from_answer_id, import_batch_id (0006, batch importu z FigJam), autor | UNIQUE uuid, UNIQUE (question_id, version_no), KEY (session_id, question_id), KEY project_id |
| `discovery_exports` (0005) | snapshot eksportu `brainstormer.discovery.v1`: version_no, set_version, scope, payload JSON, sha256, question_count | UNIQUE uuid, UNIQUE (session_id, version_no), KEY project_id |
| `figjam_bindings` (0006) | powiązanie sesji z boardem: file_key, page_id (powstaje przy pierwszym zastosowanym imporcie) | UNIQUE uuid, UNIQUE (session_id, file_key), KEY project_id |
| `figjam_node_map` (0006) | mapa obiekt Discovery ↔ node FigJam: kind section/question/answer, object_uuid, node_id, status active/missing (brak na boardzie nie kasuje wpisu), first/last_batch_id | UNIQUE (binding_id, node_id), UNIQUE (binding_id, kind, object_uuid), KEY project_id |
| `figjam_batches` (0006) | plik wymiany: direction export/import, uuid = batch_id, status exported/previewed/applying/partial/applied, set_version, sha256, payload, plan JSON + plan_hash, summary, applied_by/at | UNIQUE (session_id, direction, uuid), KEY (project_id, created_at) |
| `synthesis_runs` (0007) | przebieg syntezy Discovery: zakres sesji, input_hash (wersje odpowiedzi), podsumowanie JSON (liczniki faktów/hipotez/braków/sprzeczności, sesje, FigJam), request_key (idempotencja formularza) | UNIQUE uuid, UNIQUE (project_id, request_key), KEY (project_id, created_at) |
| `synthesis_proposals` (0007) | propozycja wiedzy: kind insight/gap/contradiction/followup, source_key (pytanie/grupa), input_ref (wersje odpowiedzi), type, category, title, body, refs (tokeny answer:/question:/chunk:/note:), flags, original (treść przed edycją), target_item_id + base_revision_id (aktualizacja wpisu), status pending/accepting/accepted/rejected/conflict/superseded, version (edycja), claim_token/claimed_at (atomowa akceptacja), result_item/revision, decyzja | UNIQUE uuid, UNIQUE (run_id, position), KEY (project_id, source_key, status), KEY (run_id, status) |
| `strategy_documents` (0008) | dokument strategii: uuid, type (`ux` — etap 09, `marketing` — etap 10; ten sam schemat i silnik, bez nowej migracji), title, template_id + template_version, schema_version (`bstorm.page_block.v1`), knowledge_snapshot_id, status draft, lock_version, current_revision_id, request_key (idempotencja), autorzy | UNIQUE uuid, UNIQUE (project_id, request_key), KEY (project_id, type) |
| `document_revisions` (0008) | niemutowalna rewizja: revision_no, base_revision_id, snapshot_id, origin template/manual/ai_fixture/ai/editor (etap 11, edytor plansz)/restore (etap 11, przywrócenie starej rewizji jako nowa), change_note, sections_changed, content (pełny JSON dokumentu), content_hash SHA-256, autor | UNIQUE uuid, UNIQUE (document_id, revision_no), KEY project_id |

**Treść dokumentu (etap 11, addytywnie w JSON `content`, bez migracji):** plansza `{id, type, title, layout single|two_col|three_col, hidden?, copied_from?, blocks ≤6}` (≤24 plansz na sekcję); blok `layout {span 1–3, size auto|s|m|l, align start|center|end}`, `copied_from?` (ID oryginału przy duplikacji — nowe ID + pochodzenie); sekcja `origin` + `custom`, klucz sekcji własnej `custom_[a-z0-9]{8}` (≤40 sekcji; sekcji szablonu nie da się usunąć, tylko `hidden`). Szkic edytora może mieć niepełne bloki (walidacja `draft`, braki jako `warnings`). `wp_usermeta.bstorm_editor_drafts` — ID szkiców przeglądarki zapisanych przez serwer (losowe UUID, bez treści; ≤20 na dokument). Schemat: `resources/strategy/schemas/page_block.v1.json`; przewodnik: `EDITOR_GUIDE.md`.

Każde zapytanie o materiał/wersję/fragment jest zawężone `project_id` (`SourceRepository`). Pliki: prywatny storage poza webrootem (`SOURCE_INGESTION.md`).

| `assets` (0009) | prywatne obrazy projektu: uuid, kind `background` (biblioteka teł) / `pinned` (kopia obrazu z materiału przypięta do rewizji), label, mime, bytes, width, height, luma „min,avg,max”, sha256, storage_key, source_version_uuid, archived_at, autor | UNIQUE uuid, UNIQUE (project_id, sha256), KEY project_id |
| `project_themes` (0009) | ustawienia szablonu projektu per typ raportu: settings JSON (preset?, cover?, content?, brand?), lock_version, updated_by/at; brak wiersza = pełne dziedziczenie z presetu | UNIQUE (project_id, doc_type) |
| `exports` (0009) | eksport PDF: uuid, document_id, revision_id/no, format `pdf-16x9`, status queued/running/succeeded/failed/cancelled/expired, stage, job_key, request_key, snapshot (zamrożona treść + motyw + assety z SHA) i snapshot_hash, pages, bytes, sha256, storage_key, renderer, checks JSON, error_code/message, expires_at | UNIQUE uuid, UNIQUE (project_id, request_key), KEY (project_id, document_id) |

Treść dokumentu (etap 12): `content.theme = {preset?, cover?, content?, brand?{name, footer, numbering}}`, `page.background?` (schemat `page_block.v1`, kolory `^#[0-9a-f]{6}$`). Model tła i dziedziczenie: `PDF_EXPORT_GUIDE.md`.

## Statusy (etapy 03–09)
- Projekt: `active` · `archived` (archiwum blokuje zmiany i upload).
- Wersja materiału: `pending` · `parsed` · `partial` · `unreadable` · `failed`.
- Job: `queued` · `running` · `succeeded` · `failed` · `cancelled`.
- Rewizja wiedzy: `review` · `approved` · `rejected`; konflikt źródeł: `open` · `resolved`; znacznik stale: `open` · `acknowledged`. Szczegóły: `KNOWLEDGE_SCHEMA.md`.
- Przebieg AI: `queued` · `running` · `succeeded` · `failed` · `cancelled`; propozycja: `pending` · `accepted` · `rejected` · `conflict`. Szczegóły: `AI_CONTRACT.md`.
- Sesja Discovery: `draft` · `approved` · `completed` (zmiana zestawu po zatwierdzeniu → `draft`); pytanie: `active` · `deleted`; odpowiedź: `empty` · `answered` · `unknown` · `not_applicable`. Szczegóły: `DISCOVERY_SCHEMA.md`.
- Propozycja syntezy: `pending` · `accepting` (przejęta, TTL 600 s) · `accepted` · `rejected` · `conflict` (rewizja bazowa nieaktualna) · `superseded` (zastąpiona nowszą syntezą). Szczegóły: `SYNTHESIS.md`.
- Dokument strategii: `draft` (publikacja/PDF — etapy 11–12); rewizja: origin `template` · `manual` · `ai_fixture` · `ai`; propozycja sekcji: `pending` · `accepted` · `rejected` · `conflict` (hash sekcji zmienił się od zlecenia). Szczegóły: `UX_TEMPLATE.md`.

## Role i capabilities
| Rola | Capabilities |
|---|---|
| `administrator` (WP) | wszystkie `bstorm_*` |
| `bstorm_admin` | access, read_project, edit_project, create_projects, manage_projects, manage_progress |
| `bstorm_strategist` | access, read_project, edit_project, create_projects |
| `bstorm_viewer` | access, read_project |

`ProjectPolicy`: odczyt = `manage_projects` lub (`read_project` + członkostwo); edycja = `manage_projects` lub (`edit_project` + owner/editor); członkowie = `manage_projects` lub (`edit_project` + owner). Członkostwo nie podnosi uprawnień ponad capability.

## Migracja 0010 (etap 13)
Tylko indeksy (bez zmian kolumn), idempotentna: `projects.status_updated`, `sources.project_status_updated` pod sortowanie list `updated_at DESC` ze stronicowaniem (`Support\Paging`, `?strona=`). Backup `backups/local-20261110-1259-pre-0010.sql` + restore na bazie testowej przed zastosowaniem.

## Statusy postępu
`pending` (brak raportu) · `running` · `done` · `blocked` · `failed` · `interrupted` (z raportu) · `invalid` (raport uszkodzony/niespójny). `done` tylko gdy raport poprawny, wszystkie kryteria PASS i istnieje MD. Brak procentów.

## Planowane (kolejne etapy, ADR-001 §2)
(assets, eksporty — zrealizowane w 0009: `assets`, `project_themes`, `exports`, `PDF_EXPORT_GUIDE.md`). (documents/revisions — zrealizowane w 0008: `strategy_documents`, `document_revisions`, `UX_TEMPLATE.md`). (figjam_* — zrealizowane w 0006, `FIGJAM_CONNECTOR.md`).
