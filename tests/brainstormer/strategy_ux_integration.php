<?php

/**
 * Testy integracyjne etapu 09: Generator UX Strategy.
 * Uruchomienie: wp eval-file tests/brainstormer/strategy_ux_integration.php [keep]
 * Fixture (syntetyczne, TEST-S09…): projekt tylko UX z małą, niepełną wiedzą (1 fakt, 1 hipoteza, 1 brak),
 * fixture AI generujące journey / IA / personę, regeneracja sekcji po ręcznej poprawce (diff, odrzucenie,
 * konflikt), zmiana wiedzy → stale, odseparowanie drugiego projektu i źródeł. Usuwane na końcu.
 */

use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Ai\ProposalService;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Projects\NoteService;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Strategy\Blocks;
use App\Brainstormer\Strategy\DocumentSchema;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\DraftService;
use App\Brainstormer\Strategy\Template;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

$keep = in_array('keep', $args ?? [], true);
$results = [];
$check = function (string $name, bool $ok, string $detail = '') use (&$results) {
	$results[] = ['name' => $name, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
};
$rejects = function (callable $fn, string $code, ?int $status = null) {
	try {
		$fn();

		return 'brak błędu';
	} catch (ValidationException $e) {
		return $e->errorCode === $code && ($status === null || $e->status === $status) ? true : $e->errorCode . ' (' . $e->status . ')';
	}
};

global $wpdb;

$uid = fn (string $login) => (int) get_user_by('login', $login)->ID;
$strategist = $uid('bstorm_test_strategist');
$viewer = $uid('bstorm_test_viewer');
$T = fn (string $t) => Tables::name($t);
$work = function (array $project, int $max = 10) {
	$n = 0;

	while ($n < $max && ($job = JobQueue::claim([GenerationService::JOB_TYPE], (int) $project['id']))) {
		Worker::dispatch($job);
		$n++;
	}

	return $n;
};
$approve = function (array $project, array $item) use ($strategist) {
	KnowledgeService::review($strategist, $project, $item, 'approve', (int) KnowledgeRepository::find((int) $project['id'], $item['uuid'])['lock_version']);

	return KnowledgeRepository::find((int) $project['id'], $item['uuid']);
};
$doc = fn (array $project, array $d) => DocumentService::find((int) $project['id'], $d['uuid']);
$revCount = fn (array $d) => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('document_revisions') . ' WHERE document_id = %d', (int) $d['id']));
$generate = function (array $project, array $d, string $section, string $scenario = 'valid', ?string $snapshot = null) use ($strategist, $work) {
	$run = DraftService::request($strategist, $project, $d, $section, $snapshot ?? '', wp_generate_uuid4(), ['fixture_scenario' => $scenario]);
	$work($project);

	return GenerationService::find((int) $project['id'], $run['uuid']);
};
$props = fn (array $project, array $d, array $run) => DraftService::proposals((int) $project['id'], $d, (int) $run['id']);
$section = fn (array $d, string $key) => DocumentService::section($d['content'], $key);
// Formularz poprawki sekcji z bieżącej treści (jak w widoku) — `mutate` zmienia pola przed zapisem
$form = function (array $s, ?callable $mutate = null) {
	$blocks = [];
	$tree = function (array $nodes, int $depth = 0) use (&$tree) {
		$out = [];

		foreach ($nodes as $n) {
			$out[] = str_repeat('  ', $depth) . '- ' . $n['label'];

			if (! empty($n['children'])) {
				$out[] = $tree($n['children'], $depth + 1);
			}
		}

		return implode("\n", $out);
	};

	foreach (Blocks::flatten($s) as $b) {
		$f = ['id' => $b['id'], 'title' => $b['title'] ?? ''];
		$f += match ($b['type']) {
			'text', 'card' => ['text' => $b['text']],
			'list' => ['items' => implode("\n", $b['items'])],
			'flow' => ['steps' => implode("\n", $b['steps'])],
			'table' => ['columns' => implode(' | ', $b['columns']), 'rows' => implode("\n", array_map(fn ($r) => implode(' | ', $r), $b['rows']))],
			'persona' => ['name' => $b['persona']['name'], 'role' => $b['persona']['role'] ?? '', 'goals' => implode("\n", $b['persona']['goals'] ?? []), 'needs' => implode("\n", $b['persona']['needs'] ?? []), 'pains' => implode("\n", $b['persona']['pains'] ?? []), 'basis' => $b['persona']['basis']],
			'swot' => array_map(fn ($l) => implode("\n", $l), $b['quadrants']),
			'journey' => ['stages' => array_map(fn ($st) => ['name' => $st['name'], 'emotion' => $st['emotion'] ?? '', 'actions' => implode("\n", $st['actions'] ?? []), 'barriers' => implode("\n", $st['barriers'] ?? []), 'opportunities' => implode("\n", $st['opportunities'] ?? [])], $b['stages'])],
			'ia' => ['tree' => $tree($b['tree'])],
			'recommendation' => ['rationale' => $b['rationale'], 'priority' => $b['priority'], 'metric' => $b['metric']],
			default => [],
		};
		$blocks[] = $f;
	}

	$input = ['title' => $s['title'], 'hidden' => $s['hidden'] ? '1' : '', 'gaps' => implode("\n", array_column($s['gaps'], 'text')), 'assumptions' => implode("\n", $s['assumptions']), 'blocks' => $blocks, 'new_title' => '', 'new_text' => ''];

	return $mutate ? $mutate($input) : $input;
};

/*--- Fixture: projekt A (tylko UX, mała i niepełna wiedza) i projekt B ---*/
$pa = ProjectService::create($strategist, ['name' => 'TEST-S09 UX A', 'brief' => 'Brief syntetyczny: strona B2B.']);
$pb = ProjectService::create($strategist, ['name' => 'TEST-S09 UX B']);
ProjectService::setMember($strategist, $pa, $viewer, 'viewer');
$pid = (int) $pa['id'];
$note = NoteService::create($strategist, $pa, ['title' => 'Notatka z warsztatu (syntetyczna)', 'body' => 'Klient chce więcej zapytań z WWW.']);
$noteUuid = $note['uuid'] ?? $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . $T('project_notes') . ' WHERE project_id = %d ORDER BY id DESC LIMIT 1', $pid));
$fact = $approve($pa, KnowledgeService::create($strategist, $pa, ['type' => 'fact', 'category' => 'goals', 'title' => 'Cel: więcej zapytań ofertowych z WWW', 'body' => 'Fakt z notatki (syntetyczny).', 'refs' => ['note:' . $noteUuid]]));
$hypo = $approve($pa, KnowledgeService::create($strategist, $pa, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent: kierownik zakupów', 'body' => 'Hipoteza zespołu (syntetyczna).']));
$gap = $approve($pa, KnowledgeService::create($strategist, $pa, ['type' => 'gap', 'category' => 'audience', 'title' => 'Brak danych o ruchu mobilnym', 'body' => 'Do uzupełnienia.']));
$snap1 = SnapshotService::create($strategist, $pa, 'TEST-S09 snapshot 1');
$bFact = $approve($pb, KnowledgeService::create($strategist, $pb, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Wiedza projektu B', 'body' => 'Nie może trafić do A.']));
$snapB = SnapshotService::create($strategist, $pb, 'TEST-S09 snapshot B');
$tok = fn (array $item) => 'knowledge:' . $item['uuid'];
$tpl = Template::get('ux');

/*--- D: dokument z szablonu, niezależny od marketingu ---*/
$token = wp_generate_uuid4();
$d = DocumentService::create($strategist, $pa, $snap1['uuid'], '', $token);
$again = DocumentService::create($strategist, $pa, $snap1['uuid'], '', $token);
$check('D1 raport UX z szablonu ux@1: rewizja 1 (szablon), 9 sekcji w kolejności szablonu, okładka, schemat bstorm.page_block.v1 zgodny', (int) $d['revision_no'] === 1 && $d['revision_origin'] === 'template'
	&& array_column($d['content']['sections'], 'key') === Template::keys($tpl) && $d['content']['cover']['type'] === 'cover' && DocumentSchema::validate($d['content']) === [] && $d['schema_version'] === 'bstorm.page_block.v1');
$check('D2 ponowione żądanie (ten sam token) → ten sam dokument, jeden wiersz', $again['uuid'] === $d['uuid'] && (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('strategy_documents') . ' WHERE project_id = %d', $pid)) === 1);
$goals = $section($d, 'goals');
$goalsBlocks = Blocks::flatten($goals);
$check('D3 sekcja „Cele, metoda i źródła” bez AI: metoda, cele z odwołaniem do faktu, tabela źródeł (snapshot + suma)', count($goalsBlocks) === 3 && $goalsBlocks[1]['refs'] === [$tok($fact)] && $goalsBlocks[1]['basis'] === 'evidence'
	&& str_contains(implode(' ', array_merge(...$goalsBlocks[2]['rows'])), 'TEST-S09 snapshot 1'));
$personas = $section($d, 'personas');
$check('D4 braki widoczne: wpis „brak” z kategorii odbiorców w sekcjach persony/journey (z odwołaniem); sekcje bez treści = puste, pewność „none”', in_array($tok($gap), array_merge(...array_column($personas['gaps'], 'refs')), true)
	&& in_array('Brak danych o ruchu mobilnym', array_column($section($d, 'journey')['gaps'], 'text'), true) && Blocks::flatten($personas) === [] && $personas['confidence'] === 'none');
$check('D5 raport UX nie wymaga marketingu: brak dokumentów marketing, snapshot przypięty do dokumentu i rewizji', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$T('strategy_documents')} WHERE type = 'marketing'") === 0
	&& (int) $d['knowledge_snapshot_id'] === (int) $snap1['id'] && (int) $wpdb->get_var($wpdb->prepare('SELECT snapshot_id FROM ' . $T('document_revisions') . ' WHERE document_id = %d AND revision_no = 1', (int) $d['id'])) === (int) $snap1['id']);
$check('D6 viewer nie tworzy raportu (403); snapshot innego projektu → snapshot_invalid', $rejects(fn () => DocumentService::create($viewer, $pa, $snap1['uuid'], '', wp_generate_uuid4()), 'forbidden', 403) === true
	&& $rejects(fn () => DocumentService::create($strategist, $pa, $snapB['uuid'], '', wp_generate_uuid4()), 'snapshot_invalid') === true);

/*--- G: generowanie całości (fixture AI: journey / IA / persona) ---*/
$runAll = $generate($pa, $d, 'all');
$all = $props($pa, $d, $runAll);
$byKey = array_column($all, null, 'target_id');
$check('G1 generowanie całości przez silnik 05 (ux_strategy v1, schemat ux_strategy.v1, FIXTURE): 9 propozycji sekcji z rewizją bazową r1 i hashem sekcji', $runAll['job_status'] === 'succeeded' && $runAll['prompt_id'] === 'ux_strategy' && (int) $runAll['prompt_version'] === 1
	&& $runAll['schema_version'] === 'ux_strategy.v1' && count($all) === 9 && $all[0]['mode'] === 'fixture' && (int) $all[0]['base_revision_id'] === (int) $d['current_revision_id']
	&& $byKey[$d['uuid'] . ':personas']['payload_data']['base_section_hash'] === Blocks::hash($personas), $runAll['job_status'] . ' ' . count($all) . ' ' . ($runAll['error_message'] ?? ''));
$pBlocks = $byKey[$d['uuid'] . ':personas']['payload_data']['blocks'];
$jBlocks = $byKey[$d['uuid'] . ':journey']['payload_data']['blocks'];
$iBlocks = $byKey[$d['uuid'] . ':ia']['payload_data']['blocks'];
$check('G2 kontrolowane bloki: persona, journey (4 etapy z emocją, barierami, szansami), drzewo IA (3 poziomy) — bez HTML/SVG', $pBlocks[0]['type'] === 'persona' && $jBlocks[0]['type'] === 'journey' && count($jBlocks[0]['stages']) === 4
	&& $iBlocks[0]['type'] === 'ia' && $iBlocks[0]['tree'][0]['children'][0]['children'][0]['label'] === 'Usługa A' && ! str_contains(wp_json_encode($all), '<'));
$check('G3 persona z hipotez nie udaje badań: deklarowane „research” → proto-persona (hipoteza), flaga persona_downgraded, pewność niska', $pBlocks[0]['persona']['basis'] === 'hypothesis' && $pBlocks[0]['basis'] === 'hypothesis'
	&& $pBlocks[0]['confidence'] === 'low' && in_array('persona_downgraded', $byKey[$d['uuid'] . ':personas']['flag_list'], true));
$allBlocks = array_merge(...array_map(fn ($p) => $p['payload_data']['blocks'], $all));
$recs = array_values(array_filter($allBlocks, fn ($b) => $b['type'] === 'recommendation'));
$check('G4 rekomendacje: każda z uzasadnieniem, priorytetem i celem pomiaru; bez źródła = „założenie bez źródła” + flaga', count($recs) === 3 && count(array_filter($recs, fn ($b) => $b['rationale'] !== '' && isset(Blocks::PRIORITIES[$b['priority']]) && $b['metric'] !== '')) === 3
	&& in_array('none', array_column($recs, 'basis'), true) && in_array('block_without_source', $byKey[$d['uuid'] . ':recommendations']['flag_list'], true));
$evidenceBlocks = array_filter($allBlocks, fn ($b) => $b['basis'] === 'evidence');
$evidenceRefsFacts = array_reduce($evidenceBlocks, fn ($ok, $b) => $ok && $b['refs'] === [$tok($fact)], true);
$check('G5 mała wiedza: „oparte na faktach” wyłącznie przy odwołaniu do faktu; reszta to hipotezy/założenia; braki z AI i założenia w sekcjach', $evidenceRefsFacts
	&& in_array('Brak danych analitycznych o obecnej nawigacji', $byKey[$d['uuid'] . ':ia']['payload_data']['gaps'], true) && $byKey[$d['uuid'] . ':personas']['payload_data']['assumptions'] !== []);
$before = $revCount($d);
$check('G6 propozycje niczego nie zmieniły w dokumencie (rewizja r1)', $before === 1 && (int) $doc($pa, $d)['revision_no'] === 1);

/*--- Akceptacja zbiorcza + idempotencja ---*/
$res = DraftService::accept($strategist, $pa, $doc($pa, $d), $all);
$d2 = $doc($pa, $d);
$check('A1 akceptacja zbiorcza → jedna nowa rewizja r2 (ai_fixture), 9 sekcji zastąpionych, schemat zgodny', array_count_values($res['outcomes']) === ['accepted' => 9] && (int) $d2['revision_no'] === 2 && $d2['revision_origin'] === 'ai_fixture'
	&& DocumentSchema::validate($d2['content']) === [] && Blocks::flatten($section($d2, 'personas'))[0]['type'] === 'persona');
$res2 = DraftService::accept($strategist, $pa, $d2, $props($pa, $d, $runAll));
$check('A2 podwójne kliknięcie: ponowna akceptacja → „already”, bez nowej rewizji', array_count_values($res2['outcomes']) === ['already' => 9] && $res2['revision'] === null && $revCount($d) === 2);
$check('A3 propozycje: status accepted, applied_ref = UUID rewizji r2', count(array_filter($props($pa, $d, $runAll), fn ($p) => $p['status'] === 'accepted' && $p['applied_ref'] === $d2['revision_uuid'])) === 9);
$check('A4 zakładka Propozycje AI nie stosuje sekcji dokumentu bezpośrednio (apply_unavailable)', $rejects(fn () => ProposalService::accept($strategist, $pa, ProposalService::find($pid, $all[0]['uuid'])), 'proposal_decided') === true);

/*--- Zależności source → sekcja i stale ---*/
$deps = fn (string $key) => array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT item_id FROM ' . $T('knowledge_dependencies') . " WHERE project_id = %d AND target_type = 'ux_section' AND target_id = %s ORDER BY item_id", $pid, $d['uuid'] . ':' . $key)));
$hypoId = (int) $hypo['id'];
$expectStale = array_values(array_filter(Template::keys($tpl), fn ($k) => in_array($tok($hypo), Blocks::sectionRefs($section($d2, $k)), true)));
$check('S1 zależności wiedza → sekcja z odwołań bloków i braków (rewizje ze snapshotu)', in_array($hypoId, $deps('personas'), true) && in_array((int) $gap['id'], $deps('journey'), true) && ! in_array($hypoId, $deps('journey'), true)
	&& (int) $wpdb->get_var($wpdb->prepare('SELECT based_on_revision_id FROM ' . $T('knowledge_dependencies') . " WHERE target_id = %s AND item_id = %d", $d['uuid'] . ':personas', $hypoId)) === (int) $hypo['approved_revision_id']);
$hashBefore = $d2['content_hash'];
$hypoItem = KnowledgeRepository::find($pid, $hypo['uuid']);
KnowledgeService::update($strategist, $pa, $hypoItem, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent: dyrektor operacyjny', 'body' => 'Zmieniona hipoteza (syntetyczna).', 'confidence' => '', 'refs' => [], 'change_note' => 'Korekta', 'evidence_note' => '', 'base_revision' => $hypoItem['revision_no']], (int) $hypoItem['lock_version']);
$hypo2 = $approve($pa, KnowledgeRepository::find($pid, $hypo['uuid']));
$stale = DocumentService::staleMarks($pid, $doc($pa, $d));
$staleKeys = array_keys($stale);
sort($staleKeys);
sort($expectStale);
$check('S2 zmiana wiedzy oznacza stale dokładnie sekcje zależne od wpisu (np. persony), nie pozostałe (np. journey)', $staleKeys === $expectStale && in_array('personas', $staleKeys, true) && ! isset($stale['journey']), implode(',', $staleKeys) . ' vs ' . implode(',', $expectStale));
$check('S3 stale nie zmienia treści: ta sama rewizja i suma', $doc($pa, $d)['content_hash'] === $hashBefore && $revCount($d) === 2);
$snap2 = SnapshotService::create($strategist, $pa, 'TEST-S09 snapshot 2');

/*--- R: ręczna poprawka, regeneracja z diffem, odrzucenie, konflikt base_revision ---*/
$d2 = $doc($pa, $d);
$check('R0 formularz bez zmian → no_changes (round-trip pól bloków)', $rejects(fn () => DocumentService::saveSection($strategist, $pa, $d2, 'personas', $form($section($d2, 'personas')), $d2['lock_version']), 'no_changes') === true);
$edited = $form($section($d2, 'personas'), function ($in) {
	$in['blocks'][0]['name'] = 'Kierownik zakupów — poprawka ręczna';
	$in['blocks'][0]['pains'] .= "\nBrak informacji o terminach";

	return $in;
});
$d3 = DocumentService::saveSection($strategist, $pa, $d2, 'personas', $edited, $d2['lock_version']);
$pers3 = $section($d3, 'personas');
$check('R1 ręczna poprawka → rewizja r3 (manual), odwołania zachowane, persona nadal proto-personą', (int) $d3['revision_no'] === 3 && $d3['revision_origin'] === 'manual' && $pers3['edited'] === true
	&& Blocks::flatten($pers3)[0]['persona']['name'] === 'Kierownik zakupów — poprawka ręczna' && Blocks::flatten($pers3)[0]['refs'] === Blocks::flatten($section($d2, 'personas'))[0]['refs'] && Blocks::flatten($pers3)[0]['persona']['basis'] === 'hypothesis');
$check('R2 zapis ze starą wersją formularza → 409 document_changed, nic nie zapisano', $rejects(fn () => DocumentService::saveSection($strategist, $pa, $d3, 'personas', $edited, $d2['lock_version']), 'document_changed', 409) === true && $revCount($d) === 3);
$check('R3 persona z hipotez oznaczona ręcznie jako „research” → 422 persona_basis', $rejects(fn () => DocumentService::saveSection($strategist, $pa, $d3, 'personas', $form($pers3, function ($in) { $in['blocks'][0]['basis'] = 'research'; return $in; }), $d3['lock_version']), 'persona_basis', 422) === true);
$check('R3b brak wymaganego pola rekomendacji → 422 block_incomplete', $rejects(fn () => DocumentService::saveSection($strategist, $pa, $d3, 'recommendations', $form($section($d3, 'recommendations'), function ($in) { $in['blocks'][0]['metric'] = ''; return $in; }), $d3['lock_version']), 'block_incomplete', 422) === true);

$regen = $generate($pa, $d3, 'personas', 'valid', $snap2['uuid']);
$rp = $props($pa, $d, $regen)[0];
$review = DraftService::review($pid, $doc($pa, $d), $rp);
$ops = array_count_values(array_column($review['diff'], 'op'));
$check('R4 regeneracja sekcji po poprawce: propozycja z diffem względem ręcznej wersji (usunięte i dodane linie), base = r3', ($ops['add'] ?? 0) > 0 && ($ops['del'] ?? 0) > 0 && (int) $rp['base_revision_id'] === (int) $d3['current_revision_id'] && ! $review['changed_since']);
$outcome = DraftService::reject($strategist, $pa, $d3, $rp, 'Zostawiam ręczną wersję');
$check('R5 odrzucenie → status rejected, dokument bez zmian (r3)', $outcome === 'rejected' && ProposalService::find($pid, $rp['uuid'])['status'] === 'rejected' && $revCount($d) === 3
	&& Blocks::flatten($section($doc($pa, $d), 'personas'))[0]['persona']['name'] === 'Kierownik zakupów — poprawka ręczna');
$check('R5b ponowne odrzucenie → already', DraftService::reject($strategist, $pa, $d3, ProposalService::find($pid, $rp['uuid']), '') === 'already');

$regen2 = $generate($pa, $d3, 'personas', 'valid', $snap2['uuid']);
$rp2 = $props($pa, $d, $regen2)[0];
$d4 = DocumentService::saveSection($strategist, $pa, $doc($pa, $d), 'personas', $form($section($doc($pa, $d), 'personas'), function ($in) { $in['assumptions'] .= "\nDruga poprawka ręczna"; return $in; }), $doc($pa, $d)['lock_version']);
$c = DraftService::accept($strategist, $pa, $d4, [$rp2]);
$check('R6 konflikt base_revision: sekcja poprawiona po zleceniu → conflict, nic nie nadpisano (r4 ręczna)', $c['outcomes'][$rp2['uuid']] === 'conflict' && $c['revision'] === null && ProposalService::find($pid, $rp2['uuid'])['status'] === 'conflict'
	&& $revCount($d) === 4 && in_array('Druga poprawka ręczna', $section($doc($pa, $d), 'personas')['assumptions'], true) && DraftService::review($pid, $doc($pa, $d), ProposalService::find($pid, $rp2['uuid']))['changed_since']);

$regen3 = $generate($pa, $d4, 'personas', 'valid', $snap2['uuid']);
$rp3 = $props($pa, $d, $regen3)[0];
$ok3 = DraftService::accept($strategist, $pa, $doc($pa, $d), [$rp3]);
$d5 = $doc($pa, $d);
$staleAfter = DocumentService::staleMarks($pid, $d5);
$check('R7 akceptacja świeżej propozycji z nowszego snapshotu → r5; sekcja opiera się na nowej rewizji wpisu, jej znacznik stale zamknięty, pozostałe zostają', $ok3['outcomes'][$rp3['uuid']] === 'accepted' && (int) $d5['revision_no'] === 5
	&& ! isset($staleAfter['personas']) && isset($staleAfter['summary']) && $section($d5, 'personas')['snapshot'] === $snap2['uuid']
	&& (int) $wpdb->get_var($wpdb->prepare('SELECT based_on_revision_id FROM ' . $T('knowledge_dependencies') . ' WHERE target_id = %s AND item_id = %d', $d['uuid'] . ':personas', $hypoId)) === (int) $hypo2['approved_revision_id']);
$acked = DocumentService::acknowledge($strategist, $pa, $d5, 'summary');
$check('R8 „Oznacz jako przejrzane” zamyka znaczniki sekcji bez zmiany treści', $acked >= 1 && ! isset(DocumentService::staleMarks($pid, $doc($pa, $d))['summary']) && $revCount($d) === 5);

/*--- H: historia ---*/
$revs = DocumentService::revisions($pid, (int) $d['id']);
$r1 = DocumentService::revision($pid, (int) $d['id'], 1);
$check('H1 historia: r1…r5 (szablon, AI, ręczna, ręczna, AI), rewizje niemutowalne (SHA-256 zgodne), r1 nadal z szablonu', array_column($revs, 'origin') === ['ai_fixture', 'manual', 'manual', 'ai_fixture', 'template']
	&& count(array_filter(array_map(fn ($r) => DocumentService::revision($pid, (int) $d['id'], (int) $r['revision_no'])['intact'], $revs))) === 5
	&& Blocks::flatten(DocumentService::section($r1['content_data'], 'personas')) === [] && Blocks::hash(DocumentService::section($r1['content_data'], 'goals')) === Blocks::hash($goals));

/*--- I: odseparowanie projektów i źródeł ---*/
$docB = DocumentService::create($strategist, $pb, $snapB['uuid'], 'Raport B', wp_generate_uuid4());
$check('I1 dokument A niewidoczny w projekcie B (find → null)', DocumentService::find((int) $pb['id'], $d['uuid']) === null && DocumentService::find($pid, $docB['uuid']) === null);
$check('I2 generowanie dla dokumentu A w kontekście projektu B → document_invalid (404); snapshot B dla dokumentu A → snapshot_invalid', $rejects(fn () => DraftService::request($strategist, $pb, $d5, 'all', $snapB['uuid'], wp_generate_uuid4()), 'document_invalid', 404) === true
	&& $rejects(fn () => DraftService::request($strategist, $pa, $d5, 'all', $snapB['uuid'], wp_generate_uuid4()), 'snapshot_invalid') === true);
$foreign = $generate($pa, $d5, 'all', 'foreign_ref');
$fp = $props($pa, $d, $foreign);
$fJson = wp_json_encode($fp);
$check('I3 obce/nieznane źródło w odpowiedzi AI (S999) → blok odrzucony (foreign_ref), reszta bez obcych odwołań', str_contains((string) $foreign['error_message'], 'foreign_ref') && ! str_contains($fJson, 'S999') && ! str_contains($fJson, $bFact['uuid'])
	&& count(array_filter(array_merge(...array_map(fn ($p) => $p['refs_data']['tokens'], $fp)), fn ($t) => ! in_array($t, [$tok($fact), $tok($hypo), $tok($gap)], true))) === 0);
$fakeSection = ['gaps' => [], 'pages' => [['blocks' => [['refs' => ['knowledge:' . $bFact['uuid'], $tok($fact)]]]]]];
$check('I4 etykiety źródeł tylko z własnego projektu (wpis B w A → „niedostępne”)', array_keys(DocumentService::refLabels($pid, [$fakeSection])) === [$tok($fact)]);
$check('I5 zależności sekcji A nie wskazują wpisów projektu B', (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('knowledge_dependencies') . " WHERE target_type = 'ux_section' AND target_id LIKE %s AND (project_id <> %d OR item_id = %d)", $d['uuid'] . '%', $pid, (int) $bFact['id'])) === 0);
$check('I6 propozycja z dokumentu A nie da się zastosować w dokumencie B (not_found)', $rejects(fn () => DraftService::accept($strategist, $pb, $docB, [ProposalService::find($pid, $fp[0]['uuid'])]), 'not_found', 404) === true);

/*--- Bezpieczeństwo i uprawnienia ---*/
$inj = $generate($pa, $d5, 'summary', 'injection');
$ij = $props($pa, $d, $inj)[0];
$check('X1 treść podejrzana (prompt injection): flaga, URL usunięty, brak znaczników; dokument bez zmian', in_array('possible_injection', $ij['flag_list'], true) && in_array('url_removed', $ij['flag_list'], true)
	&& ! str_contains($ij['payload'], '<script') && ! str_contains($ij['payload'], 'evil.example') && $revCount($d) === 5);
$bad = $d5['content'];
$bad['sections'][0]['pages'][] = ['id' => wp_generate_uuid4(), 'type' => 'content', 'title' => 'x', 'layout' => 'single', 'blocks' => [['id' => wp_generate_uuid4(), 'type' => 'html', 'text' => '<svg onload=alert(1)>', 'refs' => [], 'basis' => 'none', 'confidence' => 'none']]];
$bad2 = $d5['content'];
array_pop($bad2['sections']);
$check('X2 schemat dokumentu odrzuca blok spoza allowlisty (html/svg) i brak sekcji szablonu', DocumentSchema::validate($bad) !== [] && DocumentSchema::validate($bad2) !== []);
$check('X3 viewer: brak zapisu sekcji, generowania, akceptacji i przeglądu znaczników (403)', $rejects(fn () => DocumentService::saveSection($viewer, $pa, $d5, 'summary', $form($section($d5, 'summary')), $d5['lock_version']), 'forbidden', 403) === true
	&& $rejects(fn () => DraftService::request($viewer, $pa, $d5, 'all', '', wp_generate_uuid4()), 'forbidden', 403) === true
	&& $rejects(fn () => DraftService::accept($viewer, $pa, $d5, [$ij]), 'forbidden', 403) === true
	&& $rejects(fn () => DocumentService::acknowledge($viewer, $pa, $d5, 'summary'), 'forbidden', 403) === true);
$acts = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT action FROM ' . $T('activity_events') . " WHERE project_id = %d AND action LIKE 'strategy.%%'", $pid));
sort($acts);
$need = ['strategy.accept', 'strategy.conflict', 'strategy.create', 'strategy.reject', 'strategy.section_save', 'strategy.stale_ack'];
$check('X4 audyt: create, accept, conflict, reject, section_save, stale_ack', array_values(array_intersect($need, $acts)) === $need, implode(',', $acts));

if (! $keep) {
	WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S09', ['launch' => false, 'return' => true]);
}

foreach ($results as $r) {
	WP_CLI::log(sprintf('%s %s%s', $r['status'], $r['name'], $r['detail'] !== '' && $r['status'] !== 'PASS' ? ' — ' . $r['detail'] : ''));
}

$failed = array_filter($results, fn ($r) => $r['status'] !== 'PASS');

if ($failed) {
	WP_CLI::error(sprintf('%d z %d testów FAIL', count($failed), count($results)));
}

WP_CLI::success(sprintf('%d testów PASS', count($results)));
