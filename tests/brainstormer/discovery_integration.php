<?php

/**
 * Testy integracyjne etapu 06: Discovery Studio.
 * Uruchomienie: wp eval-file tests/brainstormer/discovery_integration.php <wrapper_wp_cli> [keep]
 * Dane syntetyczne (projekty TEST-S06…), usuwane na końcu. AI wyłącznie w trybie fixture (bez sieci).
 * „Restart” = odczyt w nowym procesie PHP (wrapper WP-CLI), równoległe zapisy = 3 osobne procesy.
 */

use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Ai\ProposalService;
use App\Brainstormer\Discovery\AnswerConflictException;
use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Discovery\ExportService;
use App\Brainstormer\Discovery\Gaps;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

$wpCli = $args[0] ?? '';
$keep = in_array('keep', $args, true);
$results = [];

$check = function (string $name, bool $ok, string $detail = '') use (&$results) {
	$results[] = ['name' => $name, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
};
$expectError = function (callable $fn, string $code, ?int $status = null) {
	try {
		$fn();

		return 'brak błędu';
	} catch (ValidationException $e) {
		return $e->errorCode === $code && ($status === null || $e->status === $status) ? true : $e->errorCode . ' (' . $e->status . '): ' . $e->getMessage();
	}
};

global $wpdb;

$user = fn (string $login) => (int) get_user_by('login', $login)->ID;
$operator = $user('bstorm_test_operator');
$strategist = $user('bstorm_test_strategist');
$viewer = $user('bstorm_test_viewer');
$t = fn (string $name) => Tables::name($name);
$count = fn (string $table, string $where, ...$a) => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name($table) . ' WHERE ' . $where, ...$a));
$fresh = fn (array $p, array $s) => DiscoveryService::find((int) $p['id'], $s['uuid']);
$q = fn (array $p, array $s, string $uuid, bool $deleted = false) => DiscoveryService::findQuestion((int) $p['id'], (int) $s['id'], $uuid, $deleted);
$order = fn (array $s) => array_map(fn ($x) => $x['uuid'], DiscoveryService::questions((int) $s['id']));

$pa = ProjectService::create($strategist, ['name' => 'TEST-S06 Discovery A', 'brief' => 'Brief syntetyczny: strona B2B producenta, cel — więcej zapytań ofertowych.']);
$pb = ProjectService::create($operator, ['name' => 'TEST-S06 Discovery B']);

/*--- Sesja ręczna ---*/
$s = DiscoveryService::create($strategist, $pa, ['title' => 'Warsztat 1', 'goal' => 'Ustalić cele strony', 'scope' => 'WWW i lejek', 'agenda' => "10:00 Cele\n11:00 Klienci"]);
$check('S1 sesja ręczna: UUID, szkic, zestaw v1, cel/zakres/agenda', wp_is_uuid($s['uuid']) && $s['status'] === 'draft' && (int) $s['set_version'] === 1 && $s['agenda'] === "10:00 Cele\n11:00 Klienci" && ! $s['set_approved']);
$check('S2 walidacja: pusta nazwa → title_required', $expectError(fn () => DiscoveryService::create($strategist, $pa, ['title' => '  ']), 'title_required') === true);
$check('S3 viewer spoza projektu — brak zapisu (403)', $expectError(fn () => DiscoveryService::create($viewer, $pa, ['title' => 'X']), 'forbidden', 403) === true);
DiscoveryService::update($strategist, $pa, $s, ['title' => 'Warsztat 1 — cele', 'goal' => 'Cele', 'scope' => '', 'agenda' => ''], 1);
$check('S4 edycja danych sesji z lock_version; stara wersja → 409 conflict', $fresh($pa, $s)['title'] === 'Warsztat 1 — cele'
	&& $expectError(fn () => DiscoveryService::update($strategist, $pa, $s, ['title' => 'Nadpisanie'], 1), 'conflict', 409) === true && $fresh($pa, $s)['title'] === 'Warsztat 1 — cele');

/*--- Sekcje i pytania ---*/
$sec1 = DiscoveryService::addSection($strategist, $pa, $s, 'Cele', 1);
$sec2 = DiscoveryService::addSection($strategist, $pa, $s, 'Klienci', 2);
$check('Q1 sekcje z UUID; każda zmiana podbija wersję zestawu', wp_is_uuid($sec1) && wp_is_uuid($sec2) && (int) $fresh($pa, $s)['set_version'] === 3);
$q1 = DiscoveryService::addQuestion($strategist, $pa, $s, ['text' => 'Jakie są cele strony?', 'category' => 'goals', 'section' => $sec1], 'manual', null, 3);
$q2 = DiscoveryService::addQuestion($strategist, $pa, $s, ['text' => 'Jakie KPI są mierzone?', 'category' => 'goals', 'section' => $sec1]);
$q3 = DiscoveryService::addQuestion($strategist, $pa, $s, ['text' => 'Kto jest decydentem?', 'category' => 'audience']);
$q4 = DiscoveryService::addQuestion($strategist, $pa, $s, ['text' => 'Jakie segmenty klientów obsługujecie?', 'category' => 'audience', 'section' => $sec2]);
$check('Q2 pytania ręczne: stabilne UUID, wersja 1 z wierszem historii, kategoria wiedzy', count(array_filter([$q1, $q2, $q3, $q4], 'wp_is_uuid')) === 4
	&& $count('discovery_question_versions', 'question_id = %d', (int) $q($pa, $s, $q1)['id']) === 1 && $q($pa, $s, $q3)['category'] === 'audience' && $q($pa, $s, $q3)['section_id'] === null);
$check('Q3 walidacja pytania: pusta treść / zła kategoria / sekcja spoza sesji', $expectError(fn () => DiscoveryService::addQuestion($strategist, $pa, $s, ['text' => '', 'category' => 'goals']), 'text_required') === true
	&& $expectError(fn () => DiscoveryService::addQuestion($strategist, $pa, $s, ['text' => 'X?', 'category' => 'weather']), 'category_invalid') === true
	&& $expectError(fn () => DiscoveryService::addQuestion($strategist, $pa, $s, ['text' => 'X?', 'category' => 'goals', 'section' => wp_generate_uuid4()]), 'section_invalid') === true);
$check('Q4 zestaw z nieaktualną wersją → 409 set_conflict, nic nie dodano', $expectError(fn () => DiscoveryService::addQuestion($strategist, $pa, $s, ['text' => 'Spóźnione?', 'category' => 'goals'], 'manual', null, 3), 'set_conflict', 409) === true
	&& $count('discovery_questions', 'session_id = %d', (int) $s['id']) === 4);

$before = $q($pa, $s, $q1);
$r = DiscoveryService::updateQuestion($strategist, $pa, $s, $before, ['text' => 'Jakie trzy cele ma osiągnąć strona?', 'category' => 'goals', 'section' => $sec1, 'change_note' => 'doprecyzowanie'], (int) $before['lock_version']);
$after = $q($pa, $s, $q1);
$check('V1 edycja treści → wersja 2 (historia 2 wierszy), UUID bez zmian', $r['changed'] && (int) $after['version'] === 2 && $after['uuid'] === $q1
	&& array_column(DiscoveryService::questionVersions((int) $pa['id'], (int) $after['id']), 'version_no') == [2, 1]);
$r = DiscoveryService::updateQuestion($strategist, $pa, $s, $after, ['text' => $after['text'], 'category' => 'goals', 'section' => $sec1], (int) $after['lock_version']);
$check('V2 zapis bez zmian → brak nowej wersji', ! $r['changed'] && (int) $q($pa, $s, $q1)['version'] === 2);
$check('V3 edycja na nieaktualnej lock_version → 409, treść nienadpisana', $expectError(fn () => DiscoveryService::updateQuestion($strategist, $pa, $s, $before, ['text' => 'Stara sesja', 'category' => 'goals'], (int) $before['lock_version']), 'conflict', 409) === true
	&& $q($pa, $s, $q1)['text'] === 'Jakie trzy cele ma osiągnąć strona?');

/*--- Kolejność ---*/
$set = (int) $fresh($pa, $s)['set_version'];
DiscoveryService::moveQuestion($strategist, $pa, $s, $q($pa, $s, $q2), 'up', $set);
$check('O1 przestawienie w sekcji (góra/dół): kolejność zapisana', array_slice($order($s), 0, 2) === [$q2, $q1]);
$set = (int) $fresh($pa, $s)['set_version'];
$check('O2 pierwszy w górę → cannot_move; nieaktualna wersja zestawu → set_conflict (kolejność bez zmian)', $expectError(fn () => DiscoveryService::moveQuestion($strategist, $pa, $s, $q($pa, $s, $q2), 'up', $set), 'cannot_move') === true
	&& $expectError(fn () => DiscoveryService::moveQuestion($strategist, $pa, $s, $q($pa, $s, $q1), 'up', $set - 1), 'set_conflict', 409) === true && array_slice($order($s), 0, 2) === [$q2, $q1]);
$moved = $q($pa, $s, $q1);
DiscoveryService::updateQuestion($strategist, $pa, $s, $moved, ['text' => $moved['text'], 'category' => 'goals', 'section' => $sec2], (int) $moved['lock_version']);
$check('O3 przeniesienie do innej sekcji: na koniec sekcji, bez nowej wersji treści', $q($pa, $s, $q1)['section_uuid'] === $sec2 && (int) $q($pa, $s, $q1)['version'] === 2 && $order($s) === [$q2, $q4, $q1, $q3]);
DiscoveryService::moveSection($strategist, $pa, $s, $sec2, 'up', (int) $fresh($pa, $s)['set_version']);
$check('O4 przestawienie sekcji: kolejność pytań podąża za sekcjami', array_column(DiscoveryService::sections((int) $s['id']), 'uuid') === [$sec2, $sec1] && $order($s) === [$q4, $q1, $q2, $q3]);

/*--- Zestaw i zatwierdzenie ---*/
$set = (int) $fresh($pa, $s)['set_version'];
DiscoveryService::setSelected($strategist, $pa, $s, $q($pa, $s, $q3), false, $set);
$set = (int) $fresh($pa, $s)['set_version'];
$check('A1 zatwierdzenie na nieaktualnej wersji zestawu → set_conflict', $expectError(fn () => DiscoveryService::approveSet($strategist, $pa, $s, $set - 1), 'set_conflict', 409) === true && $fresh($pa, $s)['status'] === 'draft');
DiscoveryService::approveSet($strategist, $pa, $s, $set);
$sa = $fresh($pa, $s);
$check('A2 zatwierdzenie wybranego zestawu: approved, przypięta wersja zestawu i autor', $sa['status'] === 'approved' && (int) $sa['approved_set_version'] === $set && $sa['set_approved'] && (int) $sa['approved_by'] === $strategist);
$empty = DiscoveryService::create($strategist, $pa, ['title' => 'Pusta']);
$check('A3 pusty zestaw nie może zostać zatwierdzony', $expectError(fn () => DiscoveryService::approveSet($strategist, $pa, $empty, 1), 'set_empty', 422) === true);
$q5 = DiscoveryService::addQuestion($strategist, $pa, $s, ['text' => 'Jaki budżet jest przewidziany?', 'category' => 'company']);
$sa = $fresh($pa, $s);
$check('A4 zmiana po zatwierdzeniu → szkic, widoczna rozbieżność wersji', $sa['status'] === 'draft' && $sa['changed_after_approval'] && (int) $sa['approved_set_version'] === $set);

/*--- Odpowiedzi ---*/
$check('R1 brak odpowiedzi = stan empty bez wiersza', $q($pa, $s, $q4)['answer_state'] === 'empty' && $count('discovery_answers', 'session_id = %d', (int) $s['id']) === 0);
$check('R2 „Odpowiedź” bez treści → text_required; nieznany stan/źródło → błąd', $expectError(fn () => AnswerService::save($strategist, $pa, $s, $q($pa, $s, $q4), ['state' => 'answered', 'text' => ' ', 'source' => 'workshop'], 0), 'text_required') === true
	&& $expectError(fn () => AnswerService::save($strategist, $pa, $s, $q($pa, $s, $q4), ['state' => 'maybe', 'source' => 'workshop'], 0), 'state_invalid') === true
	&& $expectError(fn () => AnswerService::save($strategist, $pa, $s, $q($pa, $s, $q4), ['state' => 'unknown', 'source' => 'copy'], 0), 'source_invalid') === true);
$a1 = AnswerService::save($strategist, $pa, $s, $q($pa, $s, $q4), ['state' => 'answered', 'text' => 'MŚP i duże firmy (syntetyczne).', 'source' => 'workshop', 'source_note' => 'Zarząd'], 0);
$a2 = AnswerService::save($operator, $pa, $s, $q($pa, $s, $q4), ['state' => 'unknown', 'text' => '', 'source' => 'client'], 1);
$a3 = AnswerService::save($strategist, $pa, $s, $q($pa, $s, $q4), ['state' => 'not_applicable', 'source' => 'internal'], 2);
$a4 = AnswerService::save($strategist, $pa, $s, $q($pa, $s, $q4), ['state' => 'empty', 'text' => 'ignorowane', 'source' => 'workshop'], 3);
$hist = AnswerService::history((int) $pa['id'], (int) $q($pa, $s, $q4)['id']);
$check('R3 wersje odpowiedzi: answered → unknown → not_applicable → empty, autor i źródło per wersja', array_column($hist, 'state') === ['empty', 'not_applicable', 'unknown', 'answered']
	&& (int) $hist[2]['created_by'] === $operator && $hist[2]['source'] === 'client' && $hist[3]['source_note'] === 'Zarząd' && $hist[0]['text'] === null && $a4['version'] === 4);
$check('R4 pusta ≠ nieznana ≠ nie dotyczy (różne stany w bazie, stan bieżący empty)', count(array_unique(array_column($hist, 'state'))) === 4 && $q($pa, $s, $q4)['answer_state'] === 'empty' && (int) $q($pa, $s, $q4)['answer_version'] === 4);
$r = AnswerService::save($strategist, $pa, $s, $q($pa, $s, $q4), ['state' => 'empty', 'source' => 'workshop'], 4);
$check('R5 identyczny zapis → bez nowej wersji', ! $r['changed'] && count(AnswerService::history((int) $pa['id'], (int) $q($pa, $s, $q4)['id'])) === 4);
try {
	AnswerService::save($strategist, $pa, $s, $q($pa, $s, $q4), ['state' => 'answered', 'text' => 'Wersja ze starej karty', 'source' => 'workshop'], 2);
	$conflict = null;
} catch (AnswerConflictException $e) {
	$conflict = $e;
}
$check('R6 konflikt: zapis na wersji bazowej 2 przy bieżącej 4 → 409 z aktualną odpowiedzią i moją wersją, nic nienadpisane', $conflict && $conflict->status === 409 && (int) $conflict->current['version_no'] === 4
	&& $conflict->mine['text'] === 'Wersja ze starej karty' && count(AnswerService::history((int) $pa['id'], (int) $q($pa, $s, $q4)['id'])) === 4);
AnswerService::save($strategist, $pa, $s, $q($pa, $s, $q1), ['state' => 'answered', 'text' => 'Więcej leadów, krótsze ofertowanie.', 'source' => 'workshop'], 0);
$check('R7 odpowiedź pamięta wersję pytania, której dotyczy', (int) AnswerService::history((int) $pa['id'], (int) $q($pa, $s, $q1)['id'])[0]['question_version'] === 2);

// 3 równoległe procesy zapisują odpowiedź na tej samej wersji bazowej → dokładnie jeden zapis
$procs = [];
for ($i = 1; $i <= 3; $i++) {
	$code = sprintf('$p = App\Brainstormer\Projects\ProjectRepository::findByUuid("%s"); $s = App\Brainstormer\Discovery\DiscoveryService::find((int) $p["id"], "%s"); $q = App\Brainstormer\Discovery\DiscoveryService::findQuestion((int) $p["id"], (int) $s["id"], "%s"); usleep(200000);
		try { App\Brainstormer\Discovery\AnswerService::save(%d, $p, $s, $q, ["state" => "answered", "text" => "Proces %d", "source" => "workshop"], 0); echo "SAVED"; } catch (App\Brainstormer\Discovery\AnswerConflictException $e) { echo "CONFLICT"; }',
		$pa['uuid'], $s['uuid'], $q2, $strategist, $i);
	$procs[] = proc_open([$wpCli, 'eval', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$outs[] = $pipes[1];
}
$out = array_map(fn ($pipe) => trim(stream_get_contents($pipe)), $outs);
array_map('proc_close', $procs);
$check('R8 trzy równoległe procesy na tej samej wersji: 1 zapis, 2 konflikty, 1 wersja w bazie', count(array_filter($out, fn ($o) => str_ends_with($o, 'SAVED'))) === 1
	&& count(array_filter($out, fn ($o) => str_ends_with($o, 'CONFLICT'))) === 2 && $count('discovery_answers', 'question_id = %d', (int) $q($pa, $s, $q2)['id']) === 1, implode('|', $out));

/*--- Usuwanie i przywracanie pytań, sekcji ---*/
DiscoveryService::setQuestionStatus($strategist, $pa, $s, $q($pa, $s, $q1), false, (int) $fresh($pa, $s)['set_version']);
$check('D1 usunięcie pytania: miękkie, odpowiedzi i wersje zachowane', ! $q($pa, $s, $q1) && $q($pa, $s, $q1, true)['status'] === 'deleted' && $count('discovery_answers', 'question_id = %d', (int) $q($pa, $s, $q1, true)['id']) === 1);
DiscoveryService::setQuestionStatus($strategist, $pa, $s, $q($pa, $s, $q1, true), true, (int) $fresh($pa, $s)['set_version']);
$check('D2 przywrócenie: aktywne, na końcu sekcji, z odpowiedzią', $q($pa, $s, $q1)['answer_state'] === 'answered' && end(array_values(array_filter($order($s), fn ($u) => $q($pa, $s, $u)['section_uuid'] === $sec2))) === $q1);
DiscoveryService::deleteSection($strategist, $pa, $s, $sec1, (int) $fresh($pa, $s)['set_version']);
$check('D3 usunięcie sekcji: pytania przeniesione do „bez sekcji”, nic nie zginęło', count(DiscoveryService::sections((int) $s['id'])) === 1 && $q($pa, $s, $q2)['section_id'] === null && count(DiscoveryService::questions((int) $s['id'])) === 5);

/*--- Braki i sugestie ---*/
AnswerService::save($strategist, $pa, $s, $q($pa, $s, $q3), ['state' => 'unknown', 'source' => 'workshop'], 0);
$gaps = Gaps::analyze((int) $pa['id'], DiscoveryService::questions((int) $s['id']));
$check('G1 braki: obszary bez wiedzy i pytań oznaczone, sugestie bez wymuszania odpowiedzi', $gaps['areas']['competition']['missing'] && ! $gaps['areas']['goals']['missing']
	&& isset($gaps['suggestions']['area:competition:0']) && ! isset($gaps['suggestions']['area:goals:0']));
$check('G2 „nie wiadomo” → pytanie uzupełniające na początku listy; liczniki liczą tylko zestaw (q3 poza zestawem)', array_key_first($gaps['suggestions']) === 'unknown:' . $q3
	&& $gaps['unknown'] === 0 && count($gaps['suggestions']) <= Gaps::MAX_SUGGESTIONS);

/*--- AI fixture ---*/
$snap = null;
$run = GenerationService::request($strategist, $pa, 'discovery_questions', ['snapshot' => '', 'session' => $s['uuid']], wp_generate_uuid4());
while ($job = JobQueue::claim([GenerationService::JOB_TYPE], (int) $pa['id'])) {
	Worker::dispatch($job);
}
$props = ProposalService::forRun((int) $pa['id'], (int) GenerationService::find((int) $pa['id'], $run['uuid'])['id']);
$check('I1 pytania z AI (fixture): propozycje przypięte do sesji, nic nie dodano bez akceptacji', count($props) === 3 && $props[0]['target_id'] === $s['uuid'] && $props[0]['mode'] === 'fixture'
	&& count(DiscoveryService::questions((int) $s['id'])) === 5 && count(DiscoveryService::pendingProposals((int) $pa['id'], $s['uuid'])) === 3);
$setBefore = (int) $fresh($pa, $s)['set_version'];
ProposalService::accept($strategist, $pa, $props[0], ['text' => 'Jakie trzy cele biznesowe ma osiągnąć strona w 2027?']);
$aiQ = DiscoveryService::findQuestion((int) $pa['id'], (int) $s['id'], ProposalService::find((int) $pa['id'], $props[0]['uuid'])['applied_ref']);
$check('I2 akceptacja z poprawką: pytanie v1, pochodzenie ai_fixture, powiązanie z propozycją, zestaw podbity', $aiQ && $aiQ['text'] === 'Jakie trzy cele biznesowe ma osiągnąć strona w 2027?'
	&& $aiQ['origin'] === 'ai_fixture' && $aiQ['proposal_uuid'] === $props[0]['uuid'] && (int) $aiQ['version'] === 1 && (int) $fresh($pa, $s)['set_version'] === $setBefore + 1);
$aiEdit = DiscoveryService::updateQuestion($strategist, $pa, $s, $aiQ, ['text' => 'Jakie cele ma strona?', 'category' => $aiQ['category']], (int) $aiQ['lock_version']);
$check('I3 pytanie z AI jest edytowalne i wersjonowane jak ręczne', $aiEdit['version'] === 2);
$check('I4 ponowna akceptacja → proposal_decided', $expectError(fn () => ProposalService::accept($strategist, $pa, ProposalService::find((int) $pa['id'], $props[0]['uuid'])), 'proposal_decided', 409) === true);
$tmp = DiscoveryService::create($strategist, $pa, ['title' => 'Do usunięcia']);
$run2 = GenerationService::request($strategist, $pa, 'discovery_questions', ['session' => $tmp['uuid']], wp_generate_uuid4());
while ($job = JobQueue::claim([GenerationService::JOB_TYPE], (int) $pa['id'])) {
	Worker::dispatch($job);
}
$props2 = ProposalService::forRun((int) $pa['id'], (int) GenerationService::find((int) $pa['id'], $run2['uuid'])['id']);
DiscoveryService::delete($strategist, $pa, $tmp);
$check('I5 sesja usunięta po wygenerowaniu → akceptacja = konflikt (nic nie dodano)', $expectError(fn () => ProposalService::accept($strategist, $pa, $props2[0]), 'proposal_stale', 409) === true
	&& ProposalService::find((int) $pa['id'], $props2[0]['uuid'])['status'] === 'conflict');
$sb = DiscoveryService::create($operator, $pb, ['title' => 'Sesja B']);
$check('I6 sesja z innego projektu w zleceniu AI → session_invalid', $expectError(fn () => GenerationService::request($strategist, $pa, 'discovery_questions', ['session' => $sb['uuid']], wp_generate_uuid4()), 'session_invalid') === true);
$run3 = GenerationService::request($strategist, $pa, 'discovery_questions', [], wp_generate_uuid4());
while ($job = JobQueue::claim([GenerationService::JOB_TYPE], (int) $pa['id'])) {
	Worker::dispatch($job);
}
$props3 = ProposalService::forRun((int) $pa['id'], (int) GenerationService::find((int) $pa['id'], $run3['uuid'])['id']);
$check('I7 propozycja bez sesji: wymaga wyboru sesji; sesja innego projektu odrzucona', $expectError(fn () => ProposalService::accept($strategist, $pa, $props3[0]), 'session_required') === true
	&& $expectError(fn () => ProposalService::accept($strategist, $pa, $props3[0], ['session' => $sb['uuid']]), 'session_invalid') === true
	&& ProposalService::find((int) $pa['id'], $props3[0]['uuid'])['status'] === 'pending');

/*--- Eksport ---*/
$check('E1 eksport z niezatwierdzonego zestawu → set_not_approved', $expectError(fn () => ExportService::create($strategist, $pa, $fresh($pa, $s), ['sections' => [$sec2]], (int) $fresh($pa, $s)['set_version']), 'set_not_approved', 409) === true);
$set = (int) $fresh($pa, $s)['set_version'];
DiscoveryService::approveSet($strategist, $pa, $fresh($pa, $s), $set);
$check('E2 zakres spoza sesji / pusty → scope_invalid', $expectError(fn () => ExportService::create($strategist, $pa, $fresh($pa, $s), ['sections' => [$sb['uuid']]], $set), 'scope_invalid') === true
	&& $expectError(fn () => ExportService::create($strategist, $pa, $fresh($pa, $s), ['sections' => []], $set), 'scope_invalid') === true);
$e1 = ExportService::create($strategist, $pa, $fresh($pa, $s), ['sections' => [$sec2], 'include_answers' => true], $set);
$payload = $e1['payload_data'];
$uuids = array_column($payload['sections'][0]['questions'], 'uuid');
$check('E3 snapshot: format, wersja 1, wersja zestawu, tylko wybrana sekcja i pytania z zestawu', $payload['format'] === 'brainstormer.discovery.v1' && (int) $e1['version_no'] === 1 && $payload['session']['set_version'] === $set
	&& count($payload['sections']) === 1 && $payload['sections'][0]['uuid'] === $sec2 && $uuids === [$q4, $q1], implode(',', $uuids));
$check('E4 stabilne ID: UUID i wersje pytań/odpowiedzi zgodne z bazą; odpowiedź pusta jawna', $payload['sections'][0]['questions'][1]['version'] === 2 && $payload['sections'][0]['questions'][1]['answer']['state'] === 'answered'
	&& wp_is_uuid($payload['sections'][0]['questions'][1]['answer']['uuid']) && $payload['sections'][0]['questions'][0]['answer']['state'] === 'empty' && $payload['project']['uuid'] === $pa['uuid']);
$check('E5 SHA-256 zgodny; brak notatek, gdy nie wybrano', $e1['intact'] && hash('sha256', $e1['payload']) === $e1['sha256'] && ! array_key_exists('help', $payload['sections'][0]['questions'][0]));
$e2 = ExportService::create($strategist, $pa, $fresh($pa, $s), ['sections' => [$sec2, ExportService::NO_SECTION]], $set);
$all = array_merge(...array_map(fn ($x) => array_column($x['questions'], 'uuid'), $e2['payload_data']['sections']));
$check('E6 kolejny eksport → wersja 2; pytanie spoza zestawu (q3) i usunięte nie trafiają do eksportu; bez odpowiedzi', (int) $e2['version_no'] === 2 && ! in_array($q3, $all, true) && in_array($q2, $all, true)
	&& ! array_key_exists('answer', $e2['payload_data']['sections'][0]['questions'][0]));
$q4row = $q($pa, $s, $q4);
DiscoveryService::updateQuestion($strategist, $pa, $s, $q4row, ['text' => 'Zmienione po eksporcie?', 'category' => 'audience', 'section' => $sec2], (int) $q4row['lock_version']);
$e1again = ExportService::find((int) $pa['id'], (int) $s['id'], $e1['uuid']);
$check('E7 snapshot niezmienny po edycji pytania; zmiana zestawu blokuje kolejny eksport do ponownego zatwierdzenia', $e1again['payload'] === $e1['payload'] && $e1again['intact']
	&& $expectError(fn () => ExportService::create($strategist, $pa, $fresh($pa, $s), ['sections' => [$sec2]], (int) $fresh($pa, $s)['set_version']), 'set_not_approved', 409) === true);
$check('E8 IDOR: eksport A niedostępny przez sesję/projekt B', ExportService::find((int) $pb['id'], (int) $s['id'], $e1['uuid']) === null && ExportService::find((int) $pa['id'], (int) $sb['id'], $e1['uuid']) === null);

/*--- Duplikacja ---*/
$src = $fresh($pa, $s);
$d1 = DiscoveryService::duplicate($strategist, $pa, $src, 'Warsztat 2 (kopia)', false);
$origQ = DiscoveryService::questions((int) $src['id']);
$dupQ = DiscoveryService::questions((int) $d1['id']);
$check('K1 duplikacja: nowe UUID sesji, sekcji i pytań; pochodzenie zapisane; zestaw do zatwierdzenia', $d1['uuid'] !== $src['uuid'] && $d1['status'] === 'draft' && (int) $d1['source_session_id'] === (int) $src['id']
	&& count($dupQ) === count($origQ) && array_intersect(array_column($dupQ, 'uuid'), array_column($origQ, 'uuid')) === []
	&& array_intersect(array_column(DiscoveryService::sections((int) $d1['id']), 'uuid'), array_column(DiscoveryService::sections((int) $src['id']), 'uuid')) === []
	&& (int) $dupQ[0]['source_question_id'] === (int) $origQ[0]['id'] && $dupQ[0]['text'] === $origQ[0]['text']);
$check('K2 bez wyboru — odpowiedzi NIE są kopiowane', $count('discovery_answers', 'session_id = %d', (int) $d1['id']) === 0 && ! $d1['copied_answers']);
$d2 = DiscoveryService::duplicate($strategist, $pa, $src, 'Warsztat 2 (z odpowiedziami)', true);
$origAnswered = array_filter($origQ, fn ($x) => $x['answer_state'] !== 'empty');
$copies = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . $t('discovery_answers') . ' WHERE session_id = %d', (int) $d2['id']), ARRAY_A);
$check('K3 świadomy wybór: odpowiedzi skopiowane jako nowe (nowe UUID, źródło „kopia”, wskazanie oryginału)', count($copies) === count($origAnswered) && count($copies) > 0
	&& $copies[0]['source'] === 'copy' && (int) $copies[0]['copied_from_answer_id'] > 0 && ! in_array($copies[0]['uuid'], array_filter(array_column($origQ, 'answer_uuid')), true));
$check('K4 oryginał bez zmian po duplikacji', array_column(DiscoveryService::questions((int) $src['id']), 'uuid') === array_column($origQ, 'uuid') && (int) $fresh($pa, $s)['set_version'] === (int) $src['set_version']);

/*--- Restart (nowy proces) ---*/
$code = sprintf('$p = App\Brainstormer\Projects\ProjectRepository::findByUuid("%s"); $s = App\Brainstormer\Discovery\DiscoveryService::find((int) $p["id"], "%s"); $q = App\Brainstormer\Discovery\DiscoveryService::findQuestion((int) $p["id"], (int) $s["id"], "%s");
	echo json_encode(["set" => (int) $s["set_version"], "n" => count(App\Brainstormer\Discovery\DiscoveryService::questions((int) $s["id"])), "state" => $q["answer_state"], "text" => $q["answer_text"], "v" => $q["answer_version"]]);', $pa['uuid'], $s['uuid'], $q1);
$p = proc_open([$wpCli, 'eval', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$restart = json_decode(trim(stream_get_contents($pipes[1])), true);
proc_close($p);
$check('P1 po restarcie (nowy proces PHP): sesja, pytania i odpowiedzi odczytane z bazy, bez FigJam', is_array($restart) && $restart['set'] === (int) $fresh($pa, $s)['set_version'] && $restart['n'] === count(DiscoveryService::questions((int) $s['id']))
	&& $restart['state'] === 'answered' && $restart['text'] === 'Więcej leadów, krótsze ofertowanie.' && $restart['v'] === 1, json_encode($restart));

/*--- Uprawnienia i IDOR ---*/
ProjectService::setMember($strategist, $pa, $viewer, 'viewer');
$sv = $fresh($pa, $s);
$check('U1 viewer-członek: odczyt, ale brak zapisu (pytanie, odpowiedź, zestaw, eksport, duplikacja)', \App\Brainstormer\Auth\ProjectPolicy::canView($viewer, (int) $pa['id'])
	&& $expectError(fn () => DiscoveryService::addQuestion($viewer, $pa, $sv, ['text' => 'X?', 'category' => 'goals']), 'forbidden', 403) === true
	&& $expectError(fn () => AnswerService::save($viewer, $pa, $sv, $q($pa, $s, $q2), ['state' => 'unknown', 'source' => 'workshop'], 1), 'forbidden', 403) === true
	&& $expectError(fn () => DiscoveryService::approveSet($viewer, $pa, $sv, (int) $sv['set_version']), 'forbidden', 403) === true
	&& $expectError(fn () => ExportService::create($viewer, $pa, $sv, ['sections' => [$sec2]], (int) $sv['set_version']), 'forbidden', 403) === true
	&& $expectError(fn () => DiscoveryService::duplicate($viewer, $pa, $sv, 'X', false), 'forbidden', 403) === true);
$check('U2 IDOR: sesja/pytanie projektu A niedostępne przez projekt B', DiscoveryService::find((int) $pb['id'], $s['uuid']) === null && DiscoveryService::findQuestion((int) $pb['id'], (int) $s['id'], $q2) === null
	&& DiscoveryService::findQuestion((int) $pa['id'], (int) $sb['id'], $q2) === null);
$check('U3 strateg spoza projektu B — brak zapisu do sesji B (403)', $expectError(fn () => DiscoveryService::addQuestion($strategist, $pb, $sb, ['text' => 'X?', 'category' => 'goals']), 'forbidden', 403) === true);
ProjectService::setStatus($strategist, $pa, 'archived');
$archived = \App\Brainstormer\Projects\ProjectRepository::findByUuid($pa['uuid']);
$check('U4 projekt zarchiwizowany → project_archived (tylko odczyt)', $expectError(fn () => AnswerService::save($strategist, $archived, $sv, $q($pa, $s, $q2), ['state' => 'unknown', 'source' => 'workshop'], 1), 'project_archived', 409) === true);
ProjectService::setStatus($strategist, $archived, 'active');

/*--- Audyt ---*/
$check('L1 audyt: zdarzenia discovery.* z UUID, bez treści odpowiedzi', $count('activity_events', "project_id = %d AND action LIKE 'discovery.%%'", (int) $pa['id']) >= 25
	&& $count('activity_events', 'project_id = %d AND meta LIKE %s', (int) $pa['id'], '%krótsze ofertowanie%') === 0);

/*--- Sprzątanie ---*/
if (! $keep) {
	WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S06', ['launch' => false, 'return' => true]);
}

foreach ($results as $r) {
	WP_CLI::log(sprintf('%s %s%s', $r['status'], $r['name'], $r['detail'] !== '' && $r['status'] !== 'PASS' ? ' — ' . $r['detail'] : ''));
}

$failed = array_filter($results, fn ($r) => $r['status'] !== 'PASS');

if ($failed) {
	WP_CLI::error(sprintf('%d z %d testów FAIL', count($failed), count($results)));
}

WP_CLI::success(sprintf('%d testów PASS', count($results)));
