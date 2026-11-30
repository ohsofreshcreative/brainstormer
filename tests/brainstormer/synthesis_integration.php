<?php

/**
 * Testy integracyjne etapu 08: synteza Discovery → propozycje → wiedza → snapshot do strategii.
 * Uruchomienie: wp eval-file tests/brainstormer/synthesis_integration.php [keep]
 * Fixture (syntetyczne, TEST-S08…): dwie sprzeczne odpowiedzi (sesja w aplikacji vs import FigJam), puste pytanie,
 * „nie wiadomo”, ustalenie zespołu, odpowiedź z nieznanym źródłem, „nie dotyczy”. Usuwane na końcu.
 */

use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Knowledge\SourceRefs;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;
use App\Brainstormer\Synthesis\ReviewService;
use App\Brainstormer\Synthesis\StrategySnapshot;
use App\Brainstormer\Synthesis\SynthesisService;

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
$fresh = fn (array $p, array $s) => DiscoveryService::find((int) $p['id'], $s['uuid']);
$q = fn (array $p, array $s, string $uuid) => DiscoveryService::findQuestion((int) $p['id'], (int) $s['id'], $uuid);
$now = current_time('mysql', true);

/*--- Fixture ---*/
$pa = ProjectService::create($strategist, ['name' => 'TEST-S08 Synteza A']);
$pb = ProjectService::create($strategist, ['name' => 'TEST-S08 Synteza B']);
ProjectService::setMember($strategist, $pa, $viewer, 'viewer');
$pid = (int) $pa['id'];

$s1 = DiscoveryService::create($strategist, $pa, ['title' => 'Warsztat 1']);
$add = fn (string $text, string $cat) => DiscoveryService::addQuestion($strategist, $pa, $fresh($pa, $s1), ['text' => $text, 'category' => $cat]);
$qBudget = $add('Jaki jest budżet projektu?', 'company');
$qGoal = $add('Jakie są cele strony?', 'goals');
$qEmpty = $add('Kto podejmuje decyzję zakupową?', 'audience');
$qUnknown = $add('Jaki jest udział ruchu mobilnego?', 'audience');
$qInternal = $add('Kto jest główną konkurencją?', 'competition');
$qLegacy = $add('Jaka jest propozycja wartości?', 'value');
$qNa = $add('Czy sklep wymaga integracji z ERP?', 'company');
$save = fn (array $s, string $qu, array $in) => AnswerService::save($strategist, $pa, $fresh($pa, $s), $q($pa, $s, $qu), $in, (int) $q($pa, $s, $qu)['answer_version']);
$save($s1, $qBudget, ['state' => 'answered', 'text' => '50 tys. zł', 'source' => 'client']);
$save($s1, $qGoal, ['state' => 'answered', 'text' => 'Więcej zapytań ofertowych z formularza.', 'source' => 'workshop']);
$save($s1, $qUnknown, ['state' => 'unknown', 'text' => '', 'source' => 'workshop']);
$save($s1, $qInternal, ['state' => 'answered', 'text' => 'Firma Alfa (opinia zespołu).', 'source' => 'internal']);
$save($s1, $qNa, ['state' => 'not_applicable', 'text' => '', 'source' => 'workshop']);
$rawAnswer = function (array $s, string $qu, string $text, string $source, ?string $note = null, ?int $batch = null) use ($wpdb, $T, $pid, $strategist, $now, $q, $pa) {
	$question = $q($pa, $s, $qu);
	$uuid = wp_generate_uuid4();
	$wpdb->insert($T('discovery_answers'), ['uuid' => $uuid, 'project_id' => $pid, 'session_id' => (int) $s['id'], 'question_id' => (int) $question['id'], 'version_no' => (int) $question['answer_version'] + 1,
		'question_version' => (int) $question['version'], 'state' => 'answered', 'text' => $text, 'source' => $source, 'source_note' => $note, 'import_batch_id' => $batch, 'created_by' => $strategist, 'created_at' => $now]);

	return $uuid;
};
// Odpowiedź ze źródłem spoza katalogu (np. dane historyczne) — „nieznane źródło”
$legacyAnswer = $rawAnswer($s1, $qLegacy, 'Najszybsza wycena w regionie.', 'legacy');

// Sesja 2 = kopia sesji 1 bez odpowiedzi; budżet przyszedł z importu FigJam i przeczy sesji 1
$s2 = DiscoveryService::duplicate($strategist, $pa, $fresh($pa, $s1), 'Warsztat 2 (FigJam)', false);
$s2 = DiscoveryService::find($pid, $s2['uuid']);
$s2Questions = array_column(DiscoveryService::questions((int) $s2['id']), null, 'source_question_id');
$qBudget2 = $s2Questions[$q($pa, $s1, $qBudget)['id']]['uuid'];
$figjamAnswer = $rawAnswer($s2, $qBudget2, '120 tys. zł', 'figjam', 'FigJam TESTs08Board01 · node 11:4', 999999);

$foreignSession = DiscoveryService::create($strategist, $pb, ['title' => 'Obca sesja']);
$foreignQ = DiscoveryService::addQuestion($strategist, $pb, DiscoveryService::find((int) $pb['id'], $foreignSession['uuid']), ['text' => 'Obce pytanie', 'category' => 'company']);
AnswerService::save($strategist, $pb, DiscoveryService::find((int) $pb['id'], $foreignSession['uuid']), DiscoveryService::findQuestion((int) $pb['id'], (int) $foreignSession['id'], $foreignQ), ['state' => 'answered', 'text' => 'Obca odpowiedź', 'source' => 'client'], 0);
$foreignAnswer = DiscoveryService::findQuestion((int) $pb['id'], (int) $foreignSession['id'], $foreignQ)['answer_uuid'];

$maxAnswerId = (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM ' . $T('discovery_answers') . ' WHERE project_id = %d', $pid));
$answersHash = fn () => hash('sha256', wp_json_encode($wpdb->get_results($wpdb->prepare('SELECT id, uuid, question_id, version_no, state, text, source, source_note FROM ' . $T('discovery_answers') . ' WHERE project_id = %d AND id <= %d ORDER BY id', $pid, $maxAnswerId), ARRAY_A)));
$answersBefore = $answersHash();

/*--- Budowa ---*/
$check('F0 viewer nie uruchomi syntezy (403)', $rejects(fn () => SynthesisService::build($viewer, $pa, [], wp_generate_uuid4()), 'forbidden', 403) === true);
$check('F0b sesja spoza projektu → session_invalid', $rejects(fn () => SynthesisService::build($strategist, $pa, [$foreignSession['uuid']], wp_generate_uuid4()), 'session_invalid') === true);
$check('F0c projekt bez sesji → no_sessions', $rejects(fn () => SynthesisService::build($strategist, ProjectService::create($strategist, ['name' => 'TEST-S08 Pusty']), [], wp_generate_uuid4()), 'no_sessions') === true);

$token = wp_generate_uuid4();
$run = SynthesisService::build($strategist, $pa, [], $token);
$again = SynthesisService::build($strategist, $pa, [], $token);
$check('F1 podwójne wysłanie formularza syntezy → ten sam przebieg', $again['uuid'] === $run['uuid'] && (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('synthesis_runs') . ' WHERE project_id = %d', $pid)) === 1);

$props = SynthesisService::proposals($pid, (int) $run['id']);
$by = fn (string $kind, ?string $needle = null) => array_values(array_filter($props, fn ($p) => $p['kind'] === $kind && ($needle === null || str_contains($p['title'] . $p['body'], $needle))));
$contra = $by('contradiction');
$check('F2 sprzeczność: jedna propozycja z obiema odpowiedziami jawnie (50 i 120 tys.), typ „brak”, referencje do obu wersji odpowiedzi',
	count($contra) === 1 && str_contains($contra[0]['body'], '„50 tys. zł”') && str_contains($contra[0]['body'], '„120 tys. zł”') && $contra[0]['type'] === 'gap'
	&& count($contra[0]['refs_data']) === 2 && count(array_filter($contra[0]['refs_data'], fn ($r) => str_starts_with($r, 'answer:'))) === 2, json_encode(array_column($contra, 'body')));
$budgetInsights = $by('insight', 'tys. zł');
$check('F3 sprzeczne odpowiedzi nie są faktami: obie jako hipotezy z flagą „contradicted”', count($budgetInsights) === 2 && ! array_filter($budgetInsights, fn ($p) => $p['type'] !== 'hypothesis' || ! in_array('contradicted', $p['flags_data'], true)));
$gapEmpty = $by('gap', 'Kto podejmuje decyzję');
$check('F4 puste pytanie → brak (typ gap), referencja tylko do pytania, bez wymyślonej wartości + pytanie uzupełniające',
	count($gapEmpty) === 1 && $gapEmpty[0]['type'] === 'gap' && ! array_filter($gapEmpty[0]['refs_data'], fn ($r) => ! str_starts_with($r, 'question:')) && str_contains($gapEmpty[0]['body'], 'nie przyjmujemy żadnej wartości')
	&& count($by('followup', 'Kto podejmuje decyzję')) === 1);
$check('F5 „nie wiadomo” → brak z adnotacją, że nikt nie znał odpowiedzi', count($by('gap', 'nikt nie znał')) === 1);
$legacy = $by('insight', 'Najszybsza wycena');
$check('F6 nieznane źródło odpowiedzi → hipoteza z flagą source_unknown', count($legacy) === 1 && $legacy[0]['type'] === 'hypothesis' && in_array('source_unknown', $legacy[0]['flags_data'], true));
$internal = $by('insight', 'Firma Alfa');
$check('F7 ustalenie zespołu → hipoteza (team_assumption)', count($internal) === 1 && $internal[0]['type'] === 'hypothesis' && in_array('team_assumption', $internal[0]['flags_data'], true));
$goal = $by('insight', 'Więcej zapytań');
$check('F8 odpowiedź z warsztatu → fakt; puste kopie pytania w sesji 2 nie tworzą braku', count($goal) === 1 && $goal[0]['type'] === 'fact' && $by('gap', 'Jakie są cele') === [] && $by('gap', 'budżet') === []);
$check('F9 „nie dotyczy” w jednej sesji: brak propozycji, także dla pustej kopii pytania w innej sesji', array_filter($props, fn ($p) => str_contains($p['title'], 'ERP')) === [] && ($run['summary_data']['stats']['not_applicable'] ?? 0) === 1);
$answerTexts = $wpdb->get_col($wpdb->prepare('SELECT text FROM ' . $T('discovery_answers') . " WHERE project_id = %d AND state = 'answered'", $pid));
$check('F10 brak dopowiedzeń: treść każdego wniosku = dosłowna odpowiedź', ! array_filter($by('insight'), fn ($p) => ! in_array($p['body'], $answerTexts, true)));
$check('F11 każda propozycja ma pochodzenie (pytanie lub odpowiedź)', ! array_filter($props, fn ($p) => $p['refs_data'] === []));
$prov = SynthesisService::provenance($pid, array_values(array_filter($budgetInsights, fn ($p) => $p['body'] === '120 tys. zł'))[0]);
$check('F12 pochodzenie importu: sesja, pytanie, wersja odpowiedzi, źródło FigJam i node ID', $prov[0]['kind'] === 'answer' && $prov[0]['node'] === '11:4' && str_contains($prov[0]['label'], 'Warsztat 2 (FigJam)') && str_contains($prov[0]['label'], 'Import z FigJam') && str_contains($prov[0]['label'], 'FigJam node 11:4'), json_encode($prov));
$check('F13 podsumowanie: liczniki faktów, hipotez, braków, sprzeczności i FigJam', $run['summary_data']['counts']['fact'] === 1 && $run['summary_data']['counts']['hypothesis'] === 4 && $run['summary_data']['counts']['gap'] === 2
	&& $run['summary_data']['counts']['contradiction'] === 1 && $run['summary_data']['figjam']['answers'] === 1 && $run['summary_data']['figjam']['live'] === 'not_verified', json_encode($run['summary_data']['counts']));

/*--- Edycja ---*/
$g = $goal[0];
$edited = ReviewService::edit($strategist, $pa, $g, ['title' => 'Cel: więcej zapytań ofertowych', 'body' => 'Więcej zapytań ofertowych z formularza.'], 1);
$check('E1 edycja propozycji: wersja 2, oryginał zachowany', $edited['version'] === 2 && (int) $edited['edited'] === 1 && $edited['original_data']['title'] === 'Jakie są cele strony?' && $edited['title'] === 'Cel: więcej zapytań ofertowych');
$check('E2 edycja na nieaktualnej wersji → 409 proposal_changed', $rejects(fn () => ReviewService::edit($strategist, $pa, $edited, ['title' => 'X y z'], 1), 'proposal_changed', 409) === true);
$check('E3 brak nie może stać się faktem bez dowodu', $rejects(fn () => ReviewService::edit($strategist, $pa, $gapEmpty[0], ['type' => 'fact'], 1), 'fact_requires_source') === true);
$check('E4 nieznane źródło (losowy UUID odpowiedzi) → ref_outside_project', $rejects(fn () => ReviewService::edit($strategist, $pa, $edited, ['refs' => ['answer:' . wp_generate_uuid4()]], 2), 'ref_outside_project') === true);
$check('E5 odpowiedź z obcego projektu jako źródło → ref_outside_project', $rejects(fn () => ReviewService::edit($strategist, $pa, $edited, ['refs' => ['answer:' . $foreignAnswer]], 2), 'ref_outside_project') === true);
$check('E6 źródło w złym formacie → ref_outside_project', $rejects(fn () => ReviewService::edit($strategist, $pa, $edited, ['refs' => ['https://evil.example/x']], 2), 'ref_outside_project') === true);
$c2 = ReviewService::edit($strategist, $pa, $contra[0], ['type' => 'fact', 'title' => 'Sprzeczność: budżet projektu', 'refs' => []], 1);
$check('E7 sprzeczność: typ i referencje nie podlegają edycji (pozostaje jawna)', $c2['type'] === 'gap' && count($c2['refs_data']) === 2 && $c2['title'] === 'Sprzeczność: budżet projektu');
$check('E8 viewer nie edytuje (403)', $rejects(fn () => ReviewService::edit($viewer, $pa, $c2, ['title' => 'abc'], 2), 'forbidden', 403) === true);

/*--- Akceptacja ---*/
$revs = fn (int $itemId) => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('knowledge_revisions') . ' WHERE item_id = %d', $itemId));
$check('A0 akceptacja na nieaktualnej wersji formularza → 409', $rejects(fn () => ReviewService::accept($strategist, $pa, $edited, 1), 'proposal_changed', 409) === true);
$a = ReviewService::accept($strategist, $pa, $edited, 2);
$item = KnowledgeRepository::findById($pid, (int) $a['proposal']['result_item_id']);
$refs = SourceRefs::forRevision($pid, (int) $item['current_revision_id']);
$check('A1 akceptacja: nowa rewizja wiedzy (origin discovery), zatwierdzona, treść po edycji, źródło = wersja odpowiedzi', $a['outcome'] === 'accepted' && $item['origin'] === 'discovery' && $item['status'] === 'approved'
	&& $item['title'] === 'Cel: więcej zapytań ofertowych' && $item['evidence'] === 'sourced' && $refs[0]['ref_kind'] === 'answer' && $refs[0]['token'] === $g['refs_data'][0], json_encode([$a['outcome'], $item['status'] ?? null]));
$b = ReviewService::accept($strategist, $pa, $a['proposal']);
$check('A2 podwójne kliknięcie: drugi accept = „already”, bez kolejnej rewizji i wpisu', $b['outcome'] === 'already' && $revs((int) $item['id']) === 1
	&& (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('knowledge_items') . " WHERE project_id = %d AND origin = 'discovery'", $pid)) === 1);
// Równoległe żądanie: propozycja przejęta przez inne żądanie (świeże przejęcie)
$gp = $gapEmpty[0];
$wpdb->update($T('synthesis_proposals'), ['status' => 'accepting', 'claim_token' => wp_generate_uuid4(), 'claimed_at' => current_time('mysql', true)], ['id' => (int) $gp['id']]);
$check('A3 równoległa akceptacja w toku → 409 accept_in_progress', $rejects(fn () => ReviewService::accept($strategist, $pa, $gp), 'accept_in_progress', 409) === true);
$wpdb->update($T('synthesis_proposals'), ['claimed_at' => gmdate('Y-m-d H:i:s', time() - 3600)], ['id' => (int) $gp['id']]);
$gr = ReviewService::accept($strategist, $pa, $gp);
$gItem = KnowledgeRepository::findById($pid, (int) $gr['proposal']['result_item_id']);
$check('A4 przerwana akceptacja przejęta po czasie; brak zatwierdzony jako „brak” bez evidence', $gr['outcome'] === 'accepted' && $gItem['type'] === 'gap' && $gItem['evidence'] === 'none' && $gItem['status'] === 'approved');
$check('A5 viewer nie akceptuje (403)', $rejects(fn () => ReviewService::accept($viewer, $pa, $by('insight', 'Firma Alfa')[0]), 'forbidden', 403) === true);

/*--- Odrzucenie ---*/
$check('R1 odrzucenie sprzeczności bez uzasadnienia → note_required', $rejects(fn () => ReviewService::reject($strategist, $pa, $c2, ''), 'note_required') === true);
$fig = array_values(array_filter($budgetInsights, fn ($p) => $p['body'] === '120 tys. zł'))[0];
$r1 = ReviewService::reject($strategist, $pa, $fig, 'Wartość z boardu bez potwierdzenia klienta');
$r2 = ReviewService::reject($strategist, $pa, SynthesisService::proposal($pid, $fig['uuid']), '');
$check('R2 odrzucenie i ponowne odrzucenie (no-op)', $r1['outcome'] === 'rejected' && $r2['outcome'] === 'already' && $r1['proposal']['decision_note'] === 'Wartość z boardu bez potwierdzenia klienta');
$check('R3 odrzuconej nie można zaakceptować', $rejects(fn () => ReviewService::accept($strategist, $pa, SynthesisService::proposal($pid, $fig['uuid'])), 'proposal_decided', 409) === true);

/*--- Batch ---*/
$batch1 = ReviewService::batch($strategist, $pa, $run, 'accept', [$c2['uuid'], $by('followup', 'Która odpowiedź')[0]['uuid'], $by('followup', 'Kto podejmuje')[0]['uuid'], $a['proposal']['uuid'], wp_generate_uuid4()], [$c2['uuid'] => 2]);
$outcomes = array_column($batch1, 'outcome', 'uuid');
$check('B1 batch: sprzeczność i pytania uzupełniające zaakceptowane, wcześniej zaakceptowana = „already”, obcy UUID = błąd tej pozycji', $outcomes[$c2['uuid']] === 'accepted' && $outcomes[$a['proposal']['uuid']] === 'already'
	&& count(array_filter($batch1, fn ($r) => $r['outcome'] === 'accepted')) === 3 && count(array_filter($batch1, fn ($r) => $r['outcome'] === 'error')) === 1, json_encode(array_column($batch1, 'outcome')));
$contraItem = KnowledgeRepository::findById($pid, (int) SynthesisService::proposal($pid, $c2['uuid'])['result_item_id']);
$check('B2 sprzeczność w wiedzy: wpis „brak”, zatwierdzony, z obiema odpowiedziami jako źródłami', $contraItem['type'] === 'gap' && $contraItem['status'] === 'approved' && count(SourceRefs::forRevision($pid, (int) $contraItem['current_revision_id'])) === 2);
$check('B3 pytanie uzupełniające nie tworzy wpisu wiedzy', SynthesisService::proposal($pid, $by('followup', 'Kto podejmuje')[0]['uuid'])['result_item_id'] === null);

// Konflikt wersji w batchu: odpowiedź o celach zmieniła się → nowa synteza proponuje aktualizację wpisu; w międzyczasie ktoś edytuje wpis
$save($s1, $qGoal, ['state' => 'answered', 'text' => 'Więcej zapytań ofertowych i zapisów na newsletter.', 'source' => 'client']);
$save($s1, $qEmpty, ['state' => 'answered', 'text' => 'Dyrektor operacyjny.', 'source' => 'client']);
$run2 = SynthesisService::build($strategist, $pa, [], wp_generate_uuid4());
$p2 = SynthesisService::proposals($pid, (int) $run2['id']);
$goal2 = array_values(array_filter($p2, fn ($p) => $p['kind'] === 'insight' && str_contains($p['body'], 'newsletter')))[0] ?? null;
$who2 = array_values(array_filter($p2, fn ($p) => $p['kind'] === 'insight' && str_contains($p['body'], 'Dyrektor')))[0] ?? null;
$check('B4 nowa synteza: zmieniona odpowiedź = aktualizacja tego samego wpisu z base_revision; brak → fakt dla tego samego wpisu; zaakceptowane bez zmian pominięte',
	$goal2 && (int) $goal2['target_item_id'] === (int) $item['id'] && (int) $goal2['base_revision_id'] === (int) $item['current_revision_id']
	&& $who2 && (int) $who2['target_item_id'] === (int) $gItem['id'] && ($run2['summary_data']['unchanged'] ?? 0) >= 2
	&& ! array_filter($p2, fn ($p) => $p['kind'] === 'contradiction'), json_encode($run2['summary_data']));
$check('B5 propozycje czekające w poprzedniej syntezie z tym samym wejściem nie są duplikowane', ($run2['summary_data']['pending_elsewhere'] ?? 0) >= 1 && ! array_filter($p2, fn ($p) => str_contains($p['body'], 'Firma Alfa')));
$manual = KnowledgeService::update($strategist, $pa, KnowledgeRepository::findById($pid, (int) $item['id']), ['type' => 'fact', 'category' => 'goals', 'title' => 'Cel: zapytania (ręcznie)', 'body' => 'Ręczna korekta strategisty.', 'refs' => $g['refs_data'], 'base_revision' => 1], (int) KnowledgeRepository::findById($pid, (int) $item['id'])['lock_version']);
$batch2 = ReviewService::batch($strategist, $pa, $run2, 'accept', [$goal2['uuid'], $who2['uuid']], [$goal2['uuid'] => 1, $who2['uuid'] => 1]);
$o2 = array_column($batch2, 'outcome', 'uuid');
$afterConflict = KnowledgeRepository::findById($pid, (int) $item['id']);
$check('B6 batch z konfliktem wersji: konflikt tylko dla zmienionego wpisu, druga pozycja zaakceptowana; ręczna rewizja nie nadpisana', $o2[$goal2['uuid']] === 'conflict' && $o2[$who2['uuid']] === 'accepted'
	&& $afterConflict['body'] === 'Ręczna korekta strategisty.' && SynthesisService::proposal($pid, $goal2['uuid'])['status'] === 'conflict', json_encode($o2));
$whoItem = KnowledgeRepository::findById($pid, (int) $gItem['id']);
$check('B7 brak → fakt: ten sam wpis, nowa zatwierdzona rewizja typu fakt, poprzednia (brak) w historii', $whoItem['type'] === 'fact' && $whoItem['status'] === 'approved' && $revs((int) $gItem['id']) === 2);
$rebased = ReviewService::rebase($strategist, $pa, SynthesisService::proposal($pid, $goal2['uuid']));
$check('B8 odświeżenie względem bieżącej rewizji: pending, nowa baza, wersja++', $rebased['status'] === 'pending' && (int) $rebased['base_revision_id'] === (int) $afterConflict['current_revision_id'] && $rebased['version'] === 2);
$check('B9 akceptacja ze starą wersją formularza po odświeżeniu → 409', $rejects(fn () => ReviewService::accept($strategist, $pa, $rebased, 1), 'proposal_changed', 409) === true);
$acc = ReviewService::accept($strategist, $pa, $rebased, 2);
$hist = KnowledgeRepository::revisions($pid, (int) $item['id']);
usort($hist, fn ($x, $y) => (int) $x['revision_no'] <=> (int) $y['revision_no']);
$check('B10 historia wiedzy: r1 synteza (zatwierdzona→zastąpiona), r2 ręczna, r3 synteza; bieżąca zatwierdzona = r3; notatki zmian wskazują syntezę',
	$acc['outcome'] === 'accepted' && count($hist) === 3 && str_contains((string) $hist[0]['change_note'], 'Synteza Discovery') && ! str_contains((string) $hist[1]['change_note'], 'Synteza')
	&& str_contains((string) $hist[2]['change_note'], 'Synteza Discovery') && (int) KnowledgeRepository::findById($pid, (int) $item['id'])['approved_revision_id'] === (int) $hist[2]['id'], json_encode(array_map(fn ($h) => [$h['revision_no'], $h['status'], $h['change_note']], $hist)));
$check('B11 batch: pusty wybór → selection_empty', $rejects(fn () => ReviewService::batch($strategist, $pa, $run2, 'accept', [], []), 'selection_empty') === true);
$br = ReviewService::batch($strategist, $pa, $run, 'reject', [$internal[0]['uuid'], $legacy[0]['uuid']], [], 'Do potwierdzenia z klientem');
$check('B12 batch odrzucenie z uzasadnieniem', ! array_filter($br, fn ($r) => $r['outcome'] !== 'rejected'));

/*--- Snapshot do strategii ---*/
// Nierozstrzygnięta sprzeczność: trzecia sesja (kopia) podaje inny cel → propozycja sprzeczności czeka na przegląd
$s3 = DiscoveryService::duplicate($strategist, $pa, $fresh($pa, $s1), 'Warsztat 3', false);
$s3 = DiscoveryService::find($pid, $s3['uuid']);
$s3q = array_column(DiscoveryService::questions((int) $s3['id']), null, 'source_question_id');
$rawAnswer($s3, $s3q[$q($pa, $s1, $qGoal)['id']]['uuid'], 'Sprzedaż online.', 'client');
$run3 = SynthesisService::build($strategist, $pa, [], wp_generate_uuid4());
$p3contra = array_values(array_filter(SynthesisService::proposals($pid, (int) $run3['id']), fn ($p) => $p['kind'] === 'contradiction'));
$check('S0 nowa sprzeczność wykryta w kolejnej syntezie (cel: newsletter vs sprzedaż online)', count($p3contra) === 1 && str_contains($p3contra[0]['body'], 'Sprzedaż online.'));
$check('S1 viewer nie tworzy snapshotu (403)', $rejects(fn () => StrategySnapshot::create($viewer, $pa, $run3, ''), 'forbidden', 403) === true);
$check('S2 projekt bez zatwierdzonej wiedzy → nothing_approved', $rejects(fn () => StrategySnapshot::create($strategist, $pb, null, ''), 'nothing_approved') === true);
$snap = StrategySnapshot::create($strategist, $pa, $run3, 'TEST strategia');
$extras = StrategySnapshot::extras($snap);
$snapItems = SnapshotService::items($pid, (int) $snap['id']);
$snapBodies = array_column($snapItems, 'body');
$approvedOnly = ! array_filter($snapItems, fn ($r) => $r['status'] !== 'approved');
$check('S3 snapshot: wyłącznie zatwierdzone rewizje; bez odrzuconych wpisów (120 tys., Firma Alfa, nieznane źródło)', $approvedOnly && ! in_array('120 tys. zł', $snapBodies, true)
	&& ! array_filter($snapBodies, fn ($b) => str_contains($b, 'Firma Alfa') || str_contains($b, 'Najszybsza wycena')) && SnapshotService::verify($pid, $snap), json_encode($snapBodies));
$check('S4 sprzeczności widoczne: zatwierdzona (budżet) jako wpis + nierozstrzygnięta (cel) z syntezy', count($extras['contradiction_items']) === 1 && $extras['contradiction_items'][0] === $contraItem['uuid']
	&& count($extras['unresolved_contradictions']) === 1 && str_contains($extras['unresolved_contradictions'][0]['body'], 'Sprzedaż online.'));
$check('S5 lista braków: pytania uzupełniające zaakceptowane; brak zamieniony w fakt nie jest już brakiem', count($extras['followups']) === 2 && ! in_array($gItem['uuid'], $extras['gap_items'], true));
$check('S6 snapshot oznaczony „strategy”, przypięty do syntezy, suma listy braków zgodna; FigJam live jawnie niezweryfikowane', $snap['purpose'] === 'strategy' && (int) $snap['synthesis_run_id'] === (int) $run3['id'] && $extras['intact'] && $extras['figjam']['live'] === 'not_verified');
$wpdb->update($T('knowledge_snapshots'), ['extras' => str_replace('Sprzedaż', 'Xprzedaż', $snap['extras'])], ['id' => (int) $snap['id']]);
$check('S7 manipulacja listą braków wykrywana (suma niezgodna)', StrategySnapshot::extras(SnapshotService::find($pid, $snap['uuid']))['intact'] === false);
$wpdb->update($T('knowledge_snapshots'), ['extras' => $snap['extras']], ['id' => (int) $snap['id']]);

/*--- Oryginały i audyt ---*/
$originalsKept = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('discovery_answers') . " WHERE project_id = %d AND uuid IN (%s, %s) AND text IN ('120 tys. zł', 'Najszybsza wycena w regionie.')", $pid, $figjamAnswer, $legacyAnswer));
$check('O1 oryginalne odpowiedzi zachowane: synteza, edycja, akceptacja i odrzucenie niczego nie zmieniły (w tym odrzucona odpowiedź z FigJam)', $originalsKept === 2 && hash_equals($answersBefore, $answersHash())
	&& (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('discovery_answers') . ' WHERE project_id = %d', $pid)) === 10);
$acts = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT action FROM ' . $T('activity_events') . " WHERE project_id = %d AND action LIKE 'synthesis.%%'", $pid));
sort($acts);
$need = ['synthesis.accept', 'synthesis.batch_accept', 'synthesis.batch_reject', 'synthesis.build', 'synthesis.conflict', 'synthesis.edit', 'synthesis.rebase', 'synthesis.reject', 'synthesis.strategy_snapshot'];
$check('O2 audyt: build, edit, accept, reject, conflict, rebase, batch, snapshot', array_values(array_intersect($need, $acts)) === $need, implode(',', $acts));

if (! $keep) {
	WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S08', ['launch' => false, 'return' => true]);
}

foreach ($results as $r) {
	WP_CLI::log(sprintf('%s %s%s', $r['status'], $r['name'], $r['detail'] !== '' && $r['status'] !== 'PASS' ? ' — ' . $r['detail'] : ''));
}

$failed = array_filter($results, fn ($r) => $r['status'] !== 'PASS');

if ($failed) {
	WP_CLI::error(sprintf('%d z %d testów FAIL', count($failed), count($results)));
}

WP_CLI::success(sprintf('%d testów PASS', count($results)));
