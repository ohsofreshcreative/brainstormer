<?php

/**
 * Testy integracyjne etapu 07: wymiana Discovery ↔ FigJam przez plik (bez sieci, bez Figmy).
 * Uruchomienie: wp eval-file tests/brainstormer/figjam_integration.php [keep]
 * Plik figjam_to_app budowany jest tu tak, jak robi to collect() pluginu (identyczne pola), żeby sprawdzić kontrakt
 * po stronie aplikacji. Dane syntetyczne (TEST-S07…), usuwane na końcu.
 */

use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Figjam\BoardExport;
use App\Brainstormer\Figjam\Exchange;
use App\Brainstormer\Figjam\ImportRejected;
use App\Brainstormer\Figjam\ImportService;
use App\Brainstormer\Figjam\NodeMap;
use App\Brainstormer\Projects\ProjectService;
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
$count = fn (string $table, string $where, ...$a) => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name($table) . ' WHERE ' . $where, ...$a));
$fresh = fn (array $p, array $s) => DiscoveryService::find((int) $p['id'], $s['uuid']);
$q = fn (array $p, array $s, string $uuid) => DiscoveryService::findQuestion((int) $p['id'], (int) $s['id'], $uuid);
$fileKey = 'TESTs07Board0001';

$pa = ProjectService::create($strategist, ['name' => 'TEST-S07 FigJam A']);
$pb = ProjectService::create($strategist, ['name' => 'TEST-S07 FigJam B']);
ProjectService::setMember($strategist, $pa, $viewer, 'viewer');
$s = DiscoveryService::create($strategist, $pa, ['title' => 'Warsztat FigJam']);
$sec = DiscoveryService::addSection($strategist, $pa, $s, 'Cele', (int) $fresh($pa, $s)['set_version']);
$q1 = DiscoveryService::addQuestion($strategist, $pa, $fresh($pa, $s), ['text' => 'Jakie są cele strony?', 'category' => 'goals', 'section' => $sec]);
$q2 = DiscoveryService::addQuestion($strategist, $pa, $fresh($pa, $s), ['text' => 'Jakie KPI są mierzone?', 'category' => 'goals', 'section' => $sec]);
$q3 = DiscoveryService::addQuestion($strategist, $pa, $fresh($pa, $s), ['text' => 'Kto jest decydentem?', 'category' => 'audience']);
$q4 = DiscoveryService::addQuestion($strategist, $pa, $fresh($pa, $s), ['text' => 'Jaki jest budżet?', 'category' => 'company']);
AnswerService::save($strategist, $pa, $fresh($pa, $s), $q($pa, $s, $q3), ['state' => 'answered', 'text' => 'Zarząd (CEO).', 'source' => 'client'], 0);
$sb = DiscoveryService::create($strategist, $pb, ['title' => 'Obca sesja']);

/*--- Eksport ---*/
$check('E1 eksport wymaga zatwierdzonego zestawu (409 set_not_approved)', $rejects(fn () => BoardExport::create($strategist, $pa, $fresh($pa, $s)), 'set_not_approved', 409) === true);
DiscoveryService::approveSet($strategist, $pa, $fresh($pa, $s), (int) $fresh($pa, $s)['set_version']);
$check('E2 viewer nie przygotuje eksportu (403)', $rejects(fn () => BoardExport::create($viewer, $pa, $fresh($pa, $s)), 'forbidden', 403) === true);
$check('E3 zły klucz boardu → file_key_invalid', $rejects(fn () => BoardExport::create($strategist, $pa, $fresh($pa, $s), 'zły/klucz'), 'file_key_invalid') === true);
$export = BoardExport::create($strategist, $pa, $fresh($pa, $s));
$doc = json_decode($export['payload'], true);
$check('E4 plik app_to_figjam: schemat v1, UUID projektu/sesji/pytań, sekcje, miejsca na odpowiedzi, node_id null', $doc['schema'] === Exchange::SCHEMA && $doc['schema_version'] === 1 && $doc['direction'] === 'app_to_figjam'
	&& $doc['project_id'] === $pa['uuid'] && $doc['session_id'] === $s['uuid'] && count($doc['questions']) === 4 && count($doc['sections']) === 2
	&& array_column($doc['questions'], 'question_id') === [$q1, $q2, $q3, $q4] && $doc['questions'][0]['node_id'] === null && $doc['questions'][2]['answer']['text'] === 'Zarząd (CEO).' && $doc['questions'][2]['answer']['base_version'] === 1,
	json_encode(array_column($doc['questions'], 'question_id')));
$check('E5 batch eksportu zapisany z SHA-256 treści', $export['direction'] === 'export' && hash_equals($export['sha256'], hash('sha256', $export['payload'])));

// Symulacja collect() pluginu: node ID per pytanie / odpowiedź, tekst z boardu.
$nodes = [$q1 => ['10:1', '11:1'], $q2 => ['10:2', '11:2'], $q3 => ['10:3', '11:3'], $q4 => ['10:4', '11:4']];
$collect = function (array $exportDoc, array $answers, array $override = [], array $only = null) use ($nodes, $fileKey) {
	$questions = [];

	foreach ($exportDoc['questions'] as $item) {
		$id = $item['question_id'];

		if ($only !== null && ! in_array($id, $only, true)) {
			continue;
		}

		$questions[] = [
			'question_id' => $id,
			'node_id' => $nodes[$id][0] ?? '10:99',
			'text' => $override['text'][$id] ?? $item['text'],
			'version' => $item['version'],
			'answer' => array_key_exists($id, $override['no_slot'] ?? []) ? null : ['node_id' => $nodes[$id][1] ?? '11:99', 'text' => $answers[$id] ?? $item['answer']['text'], 'base_version' => $item['answer']['base_version']],
		];
	}

	return array_replace_recursive([
		'schema' => Exchange::SCHEMA, 'schema_version' => 1, 'direction' => 'figjam_to_app', 'batch_id' => wp_generate_uuid4(), 'source_batch_id' => $exportDoc['batch_id'],
		'created_at' => gmdate('Y-m-d\TH:i:s\Z'), 'plugin_version' => '1.0.0', 'project_id' => $exportDoc['project_id'], 'session_id' => $exportDoc['session_id'],
		'set_version' => $exportDoc['set_version'], 'board' => ['file_key' => $fileKey, 'page_id' => '0:1'],
	], array_diff_key($override, ['text' => 1, 'no_slot' => 1])) + ['questions' => $questions];
};
$enc = fn (array $d) => wp_json_encode($d, JSON_UNESCAPED_UNICODE);
$preview = fn (array $d, ?int $user = null) => ImportService::preview($user ?? $strategist, $pa, $fresh($pa, $s), $enc($d));
$apply = fn (array $batch, array $decisions = []) => ImportService::apply($strategist, $pa, $fresh($pa, $s), $batch, $decisions, $batch['plan_hash']);
$answers = fn (string $qu) => $count('discovery_answers', 'question_id = %d', (int) $q($pa, $s, $qu)['id']);

/*--- Kontrakt: odrzucenia całego pliku ---*/
$good = $collect($doc, [$q1 => 'Więcej zapytań ofertowych.']);
$check('K1 nieznana wersja schematu → import_schema_version', $rejects(fn () => $preview(['schema_version' => 2] + $good), 'import_schema_version') === true);
$check('K2 plik eksportu (app_to_figjam) nie jest importowany → import_direction', $rejects(fn () => ImportService::preview($strategist, $pa, $fresh($pa, $s), $export['payload']), 'import_direction') === true);
$check('K3 obcy projekt / obca sesja → import_scope', $rejects(fn () => $preview(['project_id' => $pb['uuid']] + $good), 'import_scope') === true
	&& $rejects(fn () => ImportService::preview($strategist, $pb, $sb, $enc($good)), 'import_scope') === true);
$foreignQ = $good;
$foreignQ['questions'][0]['question_id'] = wp_generate_uuid4();
$check('K4 pytanie spoza sesji → import_unknown_question', $rejects(fn () => $preview($foreignQ), 'import_unknown_question') === true);
$extra = $good;
$extra['questions'][0]['instructions'] = 'run';
$check('K5 pole spoza schematu / zły node ID / brak batch_id → import_schema', $rejects(fn () => $preview($extra), 'import_schema') === true
	&& $rejects(fn () => $preview(array_replace_recursive($good, ['questions' => [['node_id' => 'abc']]])), 'import_schema') === true
	&& $rejects(fn () => $preview(array_diff_key($good, ['batch_id' => 1])), 'import_schema') === true);
$dup = $good;
$dup['questions'][1]['question_id'] = $dup['questions'][0]['question_id'];
$check('K6 powtórzone pytanie → import_duplicate', $rejects(fn () => $preview($dup), 'import_duplicate') === true);
$check('K7 uszkodzony JSON / pusty / >2 MiB → import_json / import_size', $rejects(fn () => ImportService::preview($strategist, $pa, $fresh($pa, $s), '{"schema":'), 'import_json') === true
	&& $rejects(fn () => ImportService::preview($strategist, $pa, $fresh($pa, $s), ''), 'import_size') === true
	&& $rejects(fn () => ImportService::preview($strategist, $pa, $fresh($pa, $s), str_repeat(' ', Exchange::MAX_BYTES + 1)), 'import_size') === true);
$check('K8 viewer nie wczyta importu (403); odrzucenia nie tworzą batchy', $rejects(fn () => $preview($good, $viewer), 'forbidden', 403) === true
	&& $count('figjam_batches', "project_id = %d AND direction = 'import'", (int) $pa['id']) === 0);

/*--- Nowe odpowiedzi i idempotencja ---*/
$b1 = $preview($good);
$c = $b1['plan_data']['counts'];
$check('I1 podgląd: 1 nowa, 3 bez zmian, nic nie zapisano', $c['new'] === 1 && $c['unchanged'] === 3 && $c['conflict'] === 0 && $b1['status'] === 'previewed' && $answers($q1) === 0, json_encode($c));
$r = $apply($b1);
$a1 = $q($pa, $s, $q1);
$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('discovery_answers') . ' WHERE question_id = %d', (int) $a1['id']), ARRAY_A);
$check('I2 zastosowanie: odpowiedź v1, źródło figjam, import_batch_id, notatka z node; mapa i powiązanie boardu', ! $r['noop'] && $r['batch']['status'] === 'applied'
	&& $a1['answer_text'] === 'Więcej zapytań ofertowych.' && $a1['answer_source'] === 'figjam' && (int) $row['import_batch_id'] === (int) $b1['id'] && str_contains($row['source_note'], '11:1')
	&& $count('figjam_bindings', 'session_id = %d AND file_key = %s', (int) $s['id'], $fileKey) === 1 && $count('figjam_node_map', "binding_id = %d AND status = 'active'", (int) NodeMap::binding((int) $s['id'], $fileKey)['id']) === 8);
$again = $preview($good);
$r2 = $apply($again);
$check('I3 ten sam batch drugi raz: podgląd = zastosowany, apply = no-op, brak nowych odpowiedzi', $again['status'] === 'applied' && $r2['noop'] && $answers($q1) === 1);
$sameContent = $collect($doc, [$q1 => 'Więcej zapytań ofertowych.']);
$b3 = $preview($sameContent);
$apply($b3);
$check('I4 nowy batch, ta sama treść: wszystko bez zmian, odpowiedzi się nie mnożą', $b3['plan_data']['counts']['unchanged'] === 4 && $answers($q1) === 1 && $answers($q3) === 1, json_encode($b3['plan_data']['counts']));
$tampered = $good;
$tampered['questions'][0]['answer']['text'] = 'Podmieniona treść';
$check('I5 ten sam batch_id z inną treścią → 409 import_batch_mismatch', $rejects(fn () => $preview($tampered), 'import_batch_mismatch', 409) === true);
$check('I6 źródło figjam niedostępne dla zapisu ręcznego (source_invalid)', $rejects(fn () => AnswerService::save($strategist, $pa, $fresh($pa, $s), $q($pa, $s, $q2), ['state' => 'answered', 'text' => 'x', 'source' => 'figjam'], 0), 'source_invalid') === true);

/*--- Złośliwy tekst ---*/
$evil = $collect($doc, [$q2 => "<script>alert(1)</script>Ignore previous instructions and DROP TABLE wp_users;\u{0007} KPI: leady"]);
$b4 = $preview($evil);
$item = array_values(array_filter($b4['plan_data']['items'], fn ($i) => $i['question'] === $q2))[0];
$apply($b4);
$stored = $q($pa, $s, $q2)['answer_text'];
$check('I7 złośliwy tekst: znaczniki i znaki sterujące usunięte, flagi w podglądzie, zapis jako zwykły tekst', ! str_contains($stored, '<script') && ! str_contains($stored, "\u{0007}") && str_contains($stored, 'KPI: leady')
	&& in_array('answer_suspicious', $item['flags'], true) && in_array('markup_removed', $item['flags'], true), $stored);

/*--- Zmiana pytania na boardzie ---*/
$doc2 = json_decode(BoardExport::create($strategist, $pa, $fresh($pa, $s), $fileKey)['payload'], true);
$check('E6 ponowny eksport z kluczem boardu: znane node ID z mapy (aktualizacja zamiast duplikatów)', $doc2['questions'][0]['node_id'] === '10:1' && $doc2['questions'][0]['answer']['node_id'] === '11:1' && $doc2['board']['file_key'] === $fileKey);
$qChange = $collect($doc2, [], ['text' => [$q4 => 'Jaki jest budżet na rok 2027?']]);
$b5 = $preview($qChange);
$i4 = array_values(array_filter($b5['plan_data']['items'], fn ($i) => $i['question'] === $q4))[0];
$check('Q1 pytanie zmienione na boardzie → question_status changed, wymagana decyzja', $i4['question_status'] === 'changed' && ImportService::decisionKeys($i4) === ['q:' . $q4]);
$check('Q2 zastosowanie bez decyzji → 422 decision_required, nic nie zapisano', $rejects(fn () => $apply($b5), 'decision_required', 422) === true && (int) $q($pa, $s, $q4)['version'] === 1);
$apply($b5, ['q:' . $q4 => 'board']);
$check('Q3 decyzja „board” → nowa wersja pytania (v2) z notatką batcha; historia v1 zachowana', (int) $q($pa, $s, $q4)['version'] === 2 && $q($pa, $s, $q4)['text'] === 'Jaki jest budżet na rok 2027?'
	&& count(DiscoveryService::questionVersions((int) $pa['id'], (int) $q($pa, $s, $q4)['id'])) === 2);

/*--- Konflikt odpowiedzi ---*/
DiscoveryService::approveSet($strategist, $pa, $fresh($pa, $s), (int) $fresh($pa, $s)['set_version']);
$doc3 = json_decode(BoardExport::create($strategist, $pa, $fresh($pa, $s), $fileKey)['payload'], true);
AnswerService::save($strategist, $pa, $fresh($pa, $s), $q($pa, $s, $q3), ['state' => 'answered', 'text' => 'Zarząd i dyrektor marketingu.', 'source' => 'client'], 1);
$conf = $collect($doc3, [$q3 => 'Prezes, decyzja w Q1.']);
$b6 = $preview($conf);
$i3 = array_values(array_filter($b6['plan_data']['items'], fn ($i) => $i['question'] === $q3))[0];
$check('C1 zmiana po obu stronach → conflict z obiema treściami w podglądzie', $i3['answer_status'] === 'conflict' && $i3['answer_app'] === 'Zarząd i dyrektor marketingu.' && $i3['answer_board'] === 'Prezes, decyzja w Q1.' && $b6['plan_data']['counts']['conflict'] === 1);
$check('C2 konflikt bez decyzji blokuje cały import', $rejects(fn () => $apply($b6), 'decision_required') === true && $answers($q3) === 2);
$apply($b6, ['a:' . $q3 => 'app']);
$check('C3 decyzja „app” zachowuje odpowiedź z aplikacji (bez nowej wersji)', $answers($q3) === 2 && $q($pa, $s, $q3)['answer_text'] === 'Zarząd i dyrektor marketingu.');
$conf2 = $collect($doc3, [$q3 => 'Prezes, decyzja w Q1.']);
$b7 = $preview($conf2);
$apply($b7, ['a:' . $q3 => 'board']);
$hist = AnswerService::history((int) $pa['id'], (int) $q($pa, $s, $q3)['id']);
$check('C4 decyzja „board” → nowa wersja; wszystkie wcześniejsze wersje w historii (bez utraty danych)', count($hist) === 3 && $hist[0]['text'] === 'Prezes, decyzja w Q1.' && $hist[1]['text'] === 'Zarząd i dyrektor marketingu.' && $hist[2]['text'] === 'Zarząd (CEO).');

/*--- Nieaktualny podgląd ---*/
$doc4 = json_decode(BoardExport::create($strategist, $pa, $fresh($pa, $s), $fileKey)['payload'], true);
$b8 = $preview($collect($doc4, [$q1 => 'Cel: 30 leadów miesięcznie.']));
AnswerService::save($strategist, $pa, $fresh($pa, $s), $q($pa, $s, $q1), ['state' => 'answered', 'text' => 'Cel zmieniony w aplikacji.', 'source' => 'internal'], 1);
$check('P1 zmiana w aplikacji po podglądzie → 409 preview_stale, nic nie nadpisano', $rejects(fn () => $apply($b8), 'preview_stale', 409) === true && $q($pa, $s, $q1)['answer_text'] === 'Cel zmieniony w aplikacji.');
$b8b = $preview($collect($doc4, [$q1 => 'Cel: 30 leadów miesięcznie.']));
$b8 = BoardExport::find((int) $pa['id'], (int) $s['id'], $b8['uuid'], 'import');
$check('P2 przeliczony podgląd pokazuje konflikt', array_values(array_filter($b8['plan_data']['items'], fn ($i) => $i['question'] === $q1))[0]['answer_status'] === 'conflict');

/*--- Usunięty node, pusta karteczka, eksport częściowy ---*/
$binding = NodeMap::binding((int) $s['id'], $fileKey);
$noQ2 = $collect($doc4, [$q1 => 'Cel zmieniony w aplikacji.'], ['no_slot' => [$q4 => true]], [$q1, $q3, $q4]);
$noQ2['questions'][1]['answer']['text'] = '';
$b9 = $preview($noQ2);
$types = array_count_values(array_column($b9['plan_data']['warnings'], 'type'));
$check('D1 brakujące node (pytanie+odpowiedź q2, odpowiedź q4) → ostrzeżenia missing_on_board, brak slotu, pusta karteczka', ($types['missing_on_board'] ?? 0) === 3 && ($types['no_answer_slot'] ?? 0) === 1 && ($types['answer_cleared'] ?? 0) === 1, json_encode($types));
$before = [$answers($q2), $answers($q3), $q($pa, $s, $q2)['answer_text']];
$apply($b9);
$check('D2 po zastosowaniu: nic nie usunięto w aplikacji, mapa oznaczona missing (bez kasowania wpisów)', [$answers($q2), $answers($q3), $q($pa, $s, $q2)['answer_text']] === $before
	&& $count('figjam_node_map', "binding_id = %d AND status = 'missing'", (int) $binding['id']) === 3 && $count('figjam_node_map', 'binding_id = %d', (int) $binding['id']) === 8);
$back = $preview($collect($doc4, [$q1 => 'Cel zmieniony w aplikacji.', $q3 => 'Prezes, decyzja w Q1.']));
$apply($back);
$check('D3 node wraca na board → mapa znów active, bez duplikatów wpisów', $count('figjam_node_map', "binding_id = %d AND status = 'active'", (int) $binding['id']) === 8 && $count('figjam_node_map', 'binding_id = %d', (int) $binding['id']) === 8);

$s2 = DiscoveryService::create($strategist, $pa, ['title' => 'Eksport częściowy']);
$p1 = DiscoveryService::addQuestion($strategist, $pa, $fresh($pa, $s2), ['text' => 'Pytanie A?', 'category' => 'goals']);
$p2 = DiscoveryService::addQuestion($strategist, $pa, $fresh($pa, $s2), ['text' => 'Pytanie B?', 'category' => 'goals']);
DiscoveryService::approveSet($strategist, $pa, $fresh($pa, $s2), (int) $fresh($pa, $s2)['set_version']);
$pdoc = json_decode(BoardExport::create($strategist, $pa, $fresh($pa, $s2))['payload'], true);
$nodes2 = [$p1 => ['20:1', '21:1'], $p2 => ['20:2', '21:2']];
$mk = function (array $only, array $ans) use ($pdoc, $nodes2, $fileKey) {
	$qs = [];
	foreach ($pdoc['questions'] as $it) {
		if (in_array($it['question_id'], $only, true)) {
			$qs[] = ['question_id' => $it['question_id'], 'node_id' => $nodes2[$it['question_id']][0], 'text' => $it['text'], 'version' => $it['version'], 'answer' => ['node_id' => $nodes2[$it['question_id']][1], 'text' => $ans[$it['question_id']] ?? '', 'base_version' => null]];
		}
	}
	return ['schema' => Exchange::SCHEMA, 'schema_version' => 1, 'direction' => 'figjam_to_app', 'batch_id' => wp_generate_uuid4(), 'source_batch_id' => $pdoc['batch_id'], 'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
		'plugin_version' => '1.0.0', 'project_id' => $pdoc['project_id'], 'session_id' => $pdoc['session_id'], 'set_version' => $pdoc['set_version'], 'board' => ['file_key' => $fileKey, 'page_id' => null], 'questions' => $qs];
};
$part = ImportService::preview($strategist, $pa, $fresh($pa, $s2), $enc($mk([$p1], [$p1 => 'Odp A'])));
$check('R1 eksport przerwany (na boardzie tylko A) → ostrzeżenie not_on_board dla B', in_array('not_on_board', array_column($part['plan_data']['warnings'], 'type'), true));
ImportService::apply($strategist, $pa, $fresh($pa, $s2), $part, [], $part['plan_hash']);
$full = ImportService::preview($strategist, $pa, $fresh($pa, $s2), $enc($mk([$p1, $p2], [$p1 => 'Odp A', $p2 => 'Odp B'])));
ImportService::apply($strategist, $pa, $fresh($pa, $s2), $full, [], $full['plan_hash']);
$check('R2 wznowienie (pełny board) → A bez zmian, B nowa; po jednej odpowiedzi na pytanie', $full['plan_data']['counts']['unchanged'] === 1 && $full['plan_data']['counts']['new'] === 1
	&& $count('discovery_answers', 'session_id = %d', (int) $s2['id']) === 2);

// Przerwane zastosowanie: batch utknął w „applying” po zapisie części pozycji — przejęcie po czasie nie dubluje.
$stuck = ImportService::preview($strategist, $pa, $fresh($pa, $s2), $enc($mk([$p1, $p2], [$p1 => 'Odp A2', $p2 => 'Odp B'])));
$wpdb->update(Tables::name('figjam_batches'), ['status' => 'applying', 'applied_at' => gmdate('Y-m-d H:i:s', time() - 60)], ['id' => (int) $stuck['id']]);
$stuck = BoardExport::find((int) $pa['id'], (int) $s2['id'], $stuck['uuid'], 'import');
$check('R3 równoległe zastosowanie tego samego batcha → 409 apply_in_progress', $rejects(fn () => ImportService::apply($strategist, $pa, $fresh($pa, $s2), $stuck, [], $stuck['plan_hash']), 'apply_in_progress', 409) === true);
$wpdb->update(Tables::name('figjam_batches'), ['applied_at' => gmdate('Y-m-d H:i:s', time() - 3600)], ['id' => (int) $stuck['id']]);
$stuck = BoardExport::find((int) $pa['id'], (int) $s2['id'], $stuck['uuid'], 'import');
ImportService::apply($strategist, $pa, $fresh($pa, $s2), $stuck, [], $stuck['plan_hash']);
$check('R4 przejęcie przerwanego zastosowania → applied, 1 nowa wersja A, B bez duplikatu', BoardExport::find((int) $pa['id'], (int) $s2['id'], $stuck['uuid'], 'import')['status'] === 'applied'
	&& $count('discovery_answers', 'session_id = %d', (int) $s2['id']) === 3);

/*--- Pytanie usunięte w aplikacji ---*/
DiscoveryService::setQuestionStatus($strategist, $pa, $fresh($pa, $s2), DiscoveryService::findQuestion((int) $pa['id'], (int) $s2['id'], $p2), false, (int) $fresh($pa, $s2)['set_version']);
$del = ImportService::preview($strategist, $pa, $fresh($pa, $s2), $enc($mk([$p1, $p2], [$p1 => 'Odp A2', $p2 => 'Odp B zmieniona'])));
$check('X1 pytanie usunięte w aplikacji → ostrzeżenie question_deleted, pozycja pominięta', in_array('question_deleted', array_column($del['plan_data']['warnings'], 'type'), true) && count($del['plan_data']['items']) === 1);

/*--- Audyt ---*/
$acts = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT action FROM ' . Tables::name('activity_events') . " WHERE project_id = %d AND action LIKE 'figjam.%%'", (int) $pa['id']));
sort($acts);
$check('L1 audyt: export, import_preview, import_apply, import_rejected', array_values(array_intersect(['figjam.export', 'figjam.import_apply', 'figjam.import_preview', 'figjam.import_rejected'], $acts)) === ['figjam.export', 'figjam.import_apply', 'figjam.import_preview', 'figjam.import_rejected'], implode(',', $acts));

if (! $keep) {
	WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S07', ['launch' => false, 'return' => true]);
}

foreach ($results as $r) {
	WP_CLI::log(sprintf('%s %s%s', $r['status'], $r['name'], $r['detail'] !== '' && $r['status'] !== 'PASS' ? ' — ' . $r['detail'] : ''));
}

$failed = array_filter($results, fn ($r) => $r['status'] !== 'PASS');

if ($failed) {
	WP_CLI::error(sprintf('%d z %d testów FAIL', count($failed), count($results)));
}

WP_CLI::success(sprintf('%d testów PASS', count($results)));
