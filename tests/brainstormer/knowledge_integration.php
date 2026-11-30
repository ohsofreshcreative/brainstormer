<?php

/**
 * Testy integracyjne etapu 04: wiedza, rewizje, referencje źródeł, konflikt dwóch sesji, snapshoty,
 * zależności wiedza → sekcja i znaczniki stale, konflikty źródeł, uprawnienia i izolacja projektów.
 * Uruchomienie: wp eval-file tests/brainstormer/knowledge_integration.php <katalog_fixture> [keep]
 * Dane syntetyczne (projekty TEST-S04…), usuwane na końcu. Sekcje UX/marketing to tabela tymczasowa
 * testu — DependencyService nie zna ich treści i nie może jej zmienić.
 */

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Knowledge\ConflictService;
use App\Brainstormer\Knowledge\DependencyService;
use App\Brainstormer\Knowledge\EditConflictException;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Knowledge\SourceRefs;
use App\Brainstormer\Projects\NoteService;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Sources\SourceRepository;
use App\Brainstormer\Sources\SourceService;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\TextDiff;
use App\Brainstormer\Support\ValidationException;

$fixtures = rtrim($args[0] ?? '', '/');
$keep = in_array('keep', $args, true);
$results = [];

$check = function (string $name, bool $ok, string $detail = '') use (&$results) {
	$results[] = ['name' => $name, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
};

$expectError = function (callable $fn, string $code) {
	try {
		$fn();

		return 'brak błędu';
	} catch (ValidationException $e) {
		return $e->errorCode === $code ? true : $e->errorCode;
	}
};

global $wpdb;

$user = fn (string $login) => (int) get_user_by('login', $login)->ID;
$operator = $user('bstorm_test_operator');
$strategist = $user('bstorm_test_strategist');
$viewer = $user('bstorm_test_viewer');

$tmpFiles = [];
$upload = function (array $project, string $name) use ($fixtures, $strategist, $operator, &$tmpFiles) {
	$tmp = wp_tempnam($name);
	$tmpFiles[] = $tmp;
	copy("{$fixtures}/{$name}", $tmp);
	$owner = ProjectPolicy::membership($strategist, (int) $project['id']) ? $strategist : $operator;
	$source = SourceService::upload($owner, $project, ['tmp_name' => $tmp, 'name' => $name, 'error' => UPLOAD_ERR_OK], 'TEST ' . $name, false);

	while ($job = JobQueue::claim([SourceService::JOB_TYPE], (int) $project['id'])) {
		Worker::dispatch($job, microtime(true) + 30);
	}

	return SourceRepository::find((int) $project['id'], $source['uuid']);
};
$chunkToken = function (array $project, array $source, int $index = 0) {
	$version = SourceRepository::versionById((int) $source['current_version_id']);
	$chunk = SourceRepository::chunks((int) $project['id'], (int) $version['id'], 50)[$index];

	return sprintf('chunk:%s:%d:%d', $version['uuid'], $chunk['page'], $chunk['fragment_index']);
};
$fresh = fn (array $project, string $uuid) => KnowledgeRepository::find((int) $project['id'], $uuid);

/*--- Dane: projekt A (strateg), projekt B (operator) ---*/
$pa = ProjectService::create($strategist, ['name' => 'TEST-S04 Wiedza A', 'industry' => 'Produkcja']);
$pb = ProjectService::create($operator, ['name' => 'TEST-S04 Wiedza B', 'industry' => 'Usługi']);
$srcA = $upload($pa, 'notes.txt');
$srcB = $upload($pb, 'notes.txt');
$noteA = NoteService::create($strategist, $pa, ['title' => 'Ustalenia z rozmowy', 'body' => 'Klient: celem jest 30% leadów z WWW (dane syntetyczne).']);
$noteB = NoteService::create($operator, $pb, ['title' => 'Notatka B', 'body' => 'Treść projektu B.']);
$tokA = $chunkToken($pa, $srcA, 1);
$tokB = $chunkToken($pb, $srcB, 1);

/*--- C1: typ, wersja, status, źródło albo jawny brak evidence ---*/
$hyp = KnowledgeService::create($strategist, $pa, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent to dyrektor zakupów', 'body' => 'Przypuszczenie po pierwszej rozmowie.', 'confidence' => 'high']);
$check('K1 hipoteza bez źródła: rewizja 1, status review, jawny brak evidence', (int) $hyp['revision_no'] === 1 && $hyp['status'] === 'review' && $hyp['evidence'] === 'none' && $hyp['type'] === 'hypothesis');
$check('K2 fakt bez źródła odrzucony (422 fact_requires_source)', $expectError(fn () => KnowledgeService::create($strategist, $pa, ['type' => 'fact', 'category' => 'company', 'title' => 'X', 'body' => 'Y']), 'fact_requires_source') === true);

$fact = KnowledgeService::create($strategist, $pa, ['type' => 'fact', 'category' => 'company', 'title' => 'Klient chce skrócić ofertowanie', 'body' => 'Wprost z notatki ze spotkania.', 'refs' => [$tokA, 'note:' . $noteA['uuid']]]);
$factRefs = SourceRefs::forRevision((int) $pa['id'], (int) $fact['current_revision_id']);
$check('K3 fakt ze źródłami: fragment z lokalizacją i cytatem + notatka', $fact['evidence'] === 'sourced' && count($factRefs) === 2 && str_contains($factRefs[0]['label'], 'wiersze')
	&& str_contains($factRefs[0]['excerpt'], 'Zażółć') && $factRefs[1]['ref_kind'] === 'note', wp_json_encode(array_column($factRefs, 'label')));
$check('K4 użycie fragmentu zapisane w source_references (blokada usunięcia materiału)', SourceRepository::referenceCount((int) $pa['id'], (int) $srcA['id']) === 1);

foreach ([
	'fragment z projektu B' => $tokB,
	'notatka z projektu B' => 'note:' . $noteB['uuid'],
	'nieistniejący fragment' => preg_replace('/:\d+$/', ':999', $tokA),
	'zmyślony token' => 'chunk:../../etc:1:1',
	'URL' => 'https://example.com/plik.pdf',
] as $label => $token) {
	$r = $expectError(fn () => KnowledgeService::create($strategist, $pa, ['type' => 'fact', 'category' => 'company', 'title' => 'X', 'body' => 'Y', 'refs' => [$token]]), 'ref_outside_project');
	$check("K5 source_ref poza projektem odrzucony: {$label}", $r === true, (string) $r);
}

$check('K6 ocena pewności „wysoka” nie zmienia typu ani statusu', $fresh($pa, $hyp['uuid'])['type'] === 'hypothesis' && $fresh($pa, $hyp['uuid'])['status'] === 'review');
KnowledgeService::review($strategist, $pa, $fresh($pa, $hyp['uuid']), 'approve', (int) $fresh($pa, $hyp['uuid'])['lock_version']);
$check('K7 zatwierdzenie hipotezy nie czyni jej faktem (typ zachowany, brak evidence jawny)', $fresh($pa, $hyp['uuid'])['status'] === 'approved' && $fresh($pa, $hyp['uuid'])['type'] === 'hypothesis' && $fresh($pa, $hyp['uuid'])['evidence'] === 'none');

/*--- Rewizje i historia ---*/
$goal = KnowledgeService::create($strategist, $pa, ['type' => 'fact', 'category' => 'goals', 'title' => 'Cel: 30% leadów z WWW', 'body' => "Cel biznesowy na 2027.\nŹródło: rozmowa.", 'refs' => ['note:' . $noteA['uuid']]]);
KnowledgeService::review($strategist, $pa, $goal, 'approve', (int) $fresh($pa, $goal['uuid'])['lock_version']);
$goal = $fresh($pa, $goal['uuid']);
$rev2 = KnowledgeService::update($strategist, $pa, $goal, ['type' => 'fact', 'category' => 'goals', 'title' => 'Cel: 30% leadów z WWW', 'body' => "Cel biznesowy na 2027.\nŹródło: rozmowa z zarządem.", 'refs' => ['note:' . $noteA['uuid']], 'change_note' => 'doprecyzowanie'], (int) $goal['lock_version']);
$r1 = KnowledgeRepository::revision((int) $pa['id'], (int) $goal['id'], 1);
$goal = $fresh($pa, $goal['uuid']);
$check('R1 edycja → rewizja 2 do przeglądu; rewizja 1 nietknięta i nadal obowiązuje', (int) $rev2['revision_no'] === 2 && $rev2['status'] === 'review' && $r1['status'] === 'approved'
	&& str_ends_with($r1['body'], 'rozmowa.') && (int) $goal['approved_revision_id'] === (int) $r1['id'] && (int) $goal['current_revision_id'] === (int) $rev2['id']);
$check('R2 zapis bez zmian odrzucony (422 no_changes)', $expectError(fn () => KnowledgeService::update($strategist, $pa, $goal, ['type' => 'fact', 'category' => 'goals', 'title' => $goal['title'], 'body' => $goal['body'], 'refs' => ['note:' . $noteA['uuid']]], (int) $goal['lock_version']), 'no_changes') === true);
$ops = TextDiff::lines($r1['body'], $rev2['body']);
$check('R3 porównanie rewizji: diff linii (−/+)', in_array(['op' => 'del', 'text' => 'Źródło: rozmowa.'], $ops, true) && in_array(['op' => 'add', 'text' => 'Źródło: rozmowa z zarządem.'], $ops, true));

/*--- Snapshot ---*/
$snap1 = SnapshotService::create($strategist, $pa, 'TEST snapshot 1');
$snapItems = fn ($snap) => array_column(SnapshotService::items((int) $pa['id'], (int) $snap['id']), null, 'item_uuid');
$check('S1 snapshot zawiera tylko zatwierdzone rewizje (cel rew. 1, hipoteza; fakt do przeglądu pominięty)', (int) $snap1['item_count'] === 2 && (int) $snapItems($snap1)[$goal['uuid']]['revision_no'] === 1 && ! isset($snapItems($snap1)[$fact['uuid']]));

/*--- Zależności i stale ---*/
$wpdb->query('CREATE TEMPORARY TABLE ' . Tables::name('test_sections') . ' (id VARCHAR(64) PRIMARY KEY, document_type VARCHAR(20), content LONGTEXT, manual_edit LONGTEXT)');
$wpdb->insert(Tables::name('test_sections'), ['id' => 'ux-cele', 'document_type' => 'ux', 'content' => 'Cel strony: leady (wygenerowane).', 'manual_edit' => 'RĘCZNA POPRAWKA UX: zostawić akapit o B2B.']);
$wpdb->insert(Tables::name('test_sections'), ['id' => 'mkt-cele', 'document_type' => 'marketing', 'content' => 'Cele pozyskania: 30% leadów.', 'manual_edit' => 'RĘCZNA POPRAWKA MKT: KPI kwartalne.']);
$wpdb->insert(Tables::name('test_sections'), ['id' => 'ux-persony', 'document_type' => 'ux', 'content' => 'Persona: dyrektor zakupów.', 'manual_edit' => '']);
$sectionsHash = fn () => md5(wp_json_encode($wpdb->get_results('SELECT * FROM ' . Tables::name('test_sections') . ' ORDER BY id', ARRAY_A)));
$before = $sectionsHash();

DependencyService::link($strategist, $pa, (int) $goal['id'], 'test_section', 'ux-cele', 'ux');
DependencyService::link($strategist, $pa, (int) $goal['id'], 'test_section', 'mkt-cele', 'marketing');
DependencyService::link($strategist, $pa, (int) $fresh($pa, $hyp['uuid'])['id'], 'test_section', 'ux-persony', 'ux');
$check('D1 rejestracja zależności: oparta na zatwierdzonej rewizji', (int) DependencyService::forItem((int) $pa['id'], (int) $goal['id'])[0]['based_on_revision_id'] === (int) $r1['id']);
$check('D2 zapis nowej rewizji (bez zatwierdzenia) nie oznacza sekcji stale', DependencyService::staleFor((int) $pa['id'], 'test_section', 'ux-cele') === []);

KnowledgeService::review($strategist, $pa, $fresh($pa, $goal['uuid']), 'approve', (int) $fresh($pa, $goal['uuid'])['lock_version']);
$uxStale = DependencyService::staleFor((int) $pa['id'], 'test_section', 'ux-cele');
$mktStale = DependencyService::staleFor((int) $pa['id'], 'test_section', 'mkt-cele');
$check('D3 zmiana wspólnego celu → sekcje UX i marketing stale (to samo zdarzenie)', count($uxStale) === 1 && count($mktStale) === 1 && $uxStale[0]['event_uuid'] === $mktStale[0]['event_uuid']
	&& $uxStale[0]['event_kind'] === 'approved');
$check('D4 sekcja zależna od innego wpisu nie jest oznaczona', DependencyService::staleFor((int) $pa['id'], 'test_section', 'ux-persony') === []);
$check('D5 treść sekcji i ręczne poprawki bez zmian (brak mutacji)', $sectionsHash() === $before
	&& $wpdb->get_var('SELECT manual_edit FROM ' . Tables::name('test_sections') . " WHERE id = 'ux-cele'") === 'RĘCZNA POPRAWKA UX: zostawić akapit o B2B.');

DependencyService::acknowledge($strategist, $pa, (int) $uxStale[0]['id']);
$check('D6 potwierdzenie znacznika: UX zamknięty, marketing nadal stale, zależność → nowa rewizja', DependencyService::staleFor((int) $pa['id'], 'test_section', 'ux-cele') === []
	&& count(DependencyService::staleFor((int) $pa['id'], 'test_section', 'mkt-cele')) === 1
	&& (int) DependencyService::forItem((int) $pa['id'], (int) $goal['id'])[1]['based_on_revision_id'] === (int) $rev2['id']);

KnowledgeService::review($strategist, $pa, $fresh($pa, $goal['uuid']), 'reject', (int) $fresh($pa, $goal['uuid'])['lock_version'], 'Cel nieaktualny');
$check('D7 wycofanie zatwierdzenia (reject) → zdarzenie withdrawn, sekcje ponownie stale', DependencyService::staleFor((int) $pa['id'], 'test_section', 'ux-cele')[0]['event_kind'] === 'withdrawn'
	&& $fresh($pa, $goal['uuid'])['approved_revision_id'] === null && $sectionsHash() === $before);

/*--- Snapshot po edycji ---*/
$snap1Again = $snapItems($snap1);
$check('S2 odczyt snapshotu po edycji i zmianie zatwierdzenia: nadal rewizja 1 z dawną treścią', (int) $snap1Again[$goal['uuid']]['revision_no'] === 1 && str_ends_with($snap1Again[$goal['uuid']]['body'], 'rozmowa.')
	&& SnapshotService::verify((int) $pa['id'], $snap1));
$wpdb->update(Tables::name('knowledge_snapshot_items'), ['revision_id' => (int) $rev2['id']], ['snapshot_id' => (int) $snap1['id'], 'item_id' => (int) $goal['id']]);
$check('S3 naruszenie zapisu snapshotu wykryte sumą kontrolną', ! SnapshotService::verify((int) $pa['id'], $snap1));
$wpdb->update(Tables::name('knowledge_snapshot_items'), ['revision_id' => (int) $r1['id']], ['snapshot_id' => (int) $snap1['id'], 'item_id' => (int) $goal['id']]);
$check('S4 snapshot bez zatwierdzonej wiedzy odrzucony (projekt B)', $expectError(fn () => SnapshotService::create($operator, $pb, ''), 'nothing_approved') === true);

/*--- Konflikt dwóch sesji ---*/
$hypNow = $fresh($pa, $hyp['uuid']);
$sessionA = $hypNow;
$sessionB = $hypNow;
$inputA = ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent to dyrektor zakupów', 'body' => 'Sesja A: potwierdzone w rozmowie 2.', 'confidence' => 'high'];
$inputB = ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent to zarząd', 'body' => 'Sesja B: decyzję podejmuje zarząd.', 'confidence' => 'medium', 'base_revision' => $hypNow['revision_no']];
KnowledgeService::update($strategist, $pa, $sessionA, $inputA, (int) $sessionA['lock_version']);
$pendingUuid = null;

try {
	KnowledgeService::update($operator, $pa, $sessionB, $inputB, (int) $sessionB['lock_version']);
} catch (EditConflictException $e) {
	$pendingUuid = $e->pendingUuid;
}

$pending = $pendingUuid ? KnowledgeRepository::pendingEdit((int) $pa['id'], $pendingUuid) : null;
$afterConflict = $fresh($pa, $hyp['uuid']);
$check('L1 druga sesja na starej wersji → 409, zmiany sesji A zachowane', $pendingUuid !== null && $afterConflict['body'] === $inputA['body'] && (int) $afterConflict['revision_no'] === 2);
$check('L2 wersja sesji B nie zginęła: zapis odłożony z pełną treścią i wersją bazową', $pending && json_decode($pending['payload'], true)['body'] === $inputB['body']
	&& (int) KnowledgeRepository::revisionById((int) $pa['id'], (int) $pending['base_revision_id'])['revision_no'] === 1);
$applied = KnowledgeService::applyPending($operator, $pa, $afterConflict, $pending, (int) $afterConflict['lock_version']);
$hist = KnowledgeRepository::revisions((int) $pa['id'], (int) $hyp['id']);
$check('L3 zastosowanie odłożonego: rewizja 3 = sesja B, rewizja 2 = sesja A (obie w historii)', (int) $applied['revision_no'] === 3 && $applied['body'] === $inputB['body']
	&& $hist[1]['body'] === $inputA['body'] && KnowledgeRepository::pendingEdit((int) $pa['id'], $pendingUuid)['resolution'] === 'applied');
$check('L4 decyzja przeglądu na nieaktualnej wersji → 409', $expectError(fn () => KnowledgeService::review($strategist, $pa, $afterConflict, 'approve', (int) $afterConflict['lock_version']), 'conflict') === true);
$check('L5 ponowne zastosowanie rozstrzygniętego zapisu odrzucone', $expectError(fn () => KnowledgeService::applyPending($operator, $pa, $fresh($pa, $hyp['uuid']), KnowledgeRepository::pendingEdit((int) $pa['id'], $pendingUuid), (int) $fresh($pa, $hyp['uuid'])['lock_version']), 'pending_resolved') === true);

// Równoległe zapisy na tej samej wersji z dwóch procesów (prawdziwa współbieżność bazy)
$race = $fresh($pa, $hyp['uuid']);
$php = escapeshellarg(PHP_BINARY);
$wp = escapeshellarg($_SERVER['argv'][0]);
$socket = escapeshellarg('mysqli.default_socket=' . ini_get('mysqli.default_socket'));
$cmd = fn (string $body) => sprintf(
	"%s -d %s %s eval %s --path=%s 2>&1",
	$php, $socket, $wp,
	escapeshellarg(sprintf('try { $p = App\Brainstormer\Projects\ProjectRepository::find(%d); $i = App\Brainstormer\Knowledge\KnowledgeRepository::find(%d, "%s"); App\Brainstormer\Knowledge\KnowledgeService::update(%d, $p, $i, ["type" => "hypothesis", "category" => "audience", "title" => "Równoległy zapis", "body" => "%s"], %d); echo "OK"; } catch (App\Brainstormer\Knowledge\EditConflictException $e) { echo "CONFLICT"; }',
		(int) $pa['id'], (int) $pa['id'], $race['uuid'], $strategist, $body, (int) $race['lock_version'])),
	escapeshellarg(ABSPATH)
);
$procs = [];

foreach (['Proces 1', 'Proces 2', 'Proces 3'] as $i => $body) {
	$procs[$i] = popen($cmd($body), 'r');
}

$outcomes = array_map(fn ($p) => trim(stream_get_contents($p)) . (pclose($p) ? '' : ''), $procs);
$okCount = count(array_filter($outcomes, fn ($o) => str_ends_with($o, 'OK')));
$conflictCount = count(array_filter($outcomes, fn ($o) => str_ends_with($o, 'CONFLICT')));
$pendingCount = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('knowledge_pending_edits') . ' WHERE item_id = %d AND resolved_at IS NULL', (int) $hyp['id']));
$check('L6 3 równoległe zapisy tej samej wersji: dokładnie 1 rewizja, 2 odłożone (nic nie zginęło)', $okCount === 1 && $conflictCount === 2 && $pendingCount === 2
	&& (int) $fresh($pa, $hyp['uuid'])['revision_no'] === (int) $race['revision_no'] + 1, implode(' | ', array_map(fn ($o) => substr($o, -40), $outcomes)));

/*--- Konflikt źródeł ---*/
$f1 = KnowledgeService::create($strategist, $pa, ['type' => 'fact', 'category' => 'company', 'title' => 'Zatrudnienie: 120 osób', 'body' => 'Według briefu.', 'refs' => [$tokA]]);
$f2 = KnowledgeService::create($strategist, $pa, ['type' => 'fact', 'category' => 'company', 'title' => 'Zatrudnienie: 85 osób', 'body' => 'Według notatki.', 'refs' => ['note:' . $noteA['uuid']]]);
$conflict = ConflictService::open($strategist, $pa, $f1, $f2, 'Różne liczby zatrudnionych w dwóch źródłach.');
$check('C1 rozbieżne źródła zapisane jako konflikt; oba wpisy zachowane', $conflict['status'] === 'open' && $fresh($pa, $f1['uuid']) && $fresh($pa, $f2['uuid']));
$check('C2 zatwierdzenie wpisu z otwartym konfliktem zablokowane (409)', $expectError(fn () => KnowledgeService::review($strategist, $pa, $fresh($pa, $f1['uuid']), 'approve', (int) $fresh($pa, $f1['uuid'])['lock_version']), 'conflict_open') === true);
$check('C3 duplikat konfliktu odrzucony', $expectError(fn () => ConflictService::open($strategist, $pa, $f2, $f1, 'x'), 'conflict_exists') === true);
$check('C4 rozstrzygnięcie wymaga uzasadnienia', $expectError(fn () => ConflictService::resolve($strategist, $pa, $conflict, 'keep_a', ''), 'note_required') === true);
ConflictService::resolve($strategist, $pa, $conflict, 'keep_a', 'Brief jest nowszy (dane syntetyczne).');
KnowledgeService::review($strategist, $pa, $fresh($pa, $f1['uuid']), 'approve', (int) $fresh($pa, $f1['uuid'])['lock_version']);
$check('C5 keep_a: wpis B odrzucony (bez usuwania), wpis A można zatwierdzić', $fresh($pa, $f2['uuid'])['status'] === 'rejected' && $fresh($pa, $f1['uuid'])['status'] === 'approved'
	&& count(KnowledgeRepository::revisions((int) $pa['id'], (int) $f2['id'])) === 1);
$check('C6 ponowne rozstrzygnięcie odrzucone', $expectError(fn () => ConflictService::resolve($strategist, $pa, ConflictService::find((int) $pa['id'], $conflict['uuid']), 'keep_b', 'xyz'), 'conflict_resolved') === true);

/*--- Uprawnienia i izolacja ---*/
ProjectService::setMember($strategist, ProjectRepository::find((int) $pa['id']), $viewer, 'viewer');
$check('A1 viewer-członek: odczyt tak, zapis wiedzy 403', ProjectPolicy::canView($viewer, (int) $pa['id'])
	&& $expectError(fn () => KnowledgeService::create($viewer, $pa, ['type' => 'gap', 'category' => 'value', 'title' => 'X', 'body' => 'Y']), 'forbidden') === true);
$check('A2 strateg bez członkostwa w B: brak zapisu wiedzy B (403)', $expectError(fn () => KnowledgeService::create($strategist, $pb, ['type' => 'gap', 'category' => 'value', 'title' => 'X', 'body' => 'Y']), 'forbidden') === true);
$check('A3 IDOR: wpis A niewidoczny w kontekście projektu B (rewizje, konflikty, snapshoty)', KnowledgeRepository::find((int) $pb['id'], $goal['uuid']) === null
	&& KnowledgeRepository::revisions((int) $pb['id'], (int) $goal['id']) === [] && ConflictService::find((int) $pb['id'], $conflict['uuid']) === null
	&& SnapshotService::find((int) $pb['id'], $snap1['uuid']) === null && SourceRefs::forRevision((int) $pb['id'], (int) $fact['current_revision_id']) === []);
$check('A4 zależność do wpisu z innego projektu odrzucona', $expectError(fn () => DependencyService::link($operator, $pb, (int) $goal['id'], 'test_section', 'x', 'ux'), 'not_found') === true);

/*--- Źródła w użyciu ---*/
$check('U1 materiał używany przez wiedzę nie może zostać usunięty (409)', $expectError(fn () => SourceService::delete($strategist, $pa, SourceRepository::find((int) $pa['id'], $srcA['uuid'])), 'source_in_use') === true);
$check('U2 notatka używana przez wiedzę nie może zostać usunięta (409)', $expectError(fn () => NoteService::delete($strategist, $pa, NoteService::find((int) $pa['id'], $noteA['uuid'])), 'note_in_use') === true);

ProjectService::setStatus($strategist, ProjectRepository::find((int) $pa['id']), 'archived');
$check('A5 projekt zarchiwizowany: wiedza tylko do odczytu (409)', $expectError(fn () => KnowledgeService::create($strategist, ProjectRepository::find((int) $pa['id']), ['type' => 'gap', 'category' => 'value', 'title' => 'X', 'body' => 'Y']), 'project_archived') === true);

$check('H1 audyt: zdarzenia wiedzy z UUID wpisu (bez treści)', (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('activity_events') . " WHERE project_id = %d AND action LIKE 'knowledge.%%' AND object_id = %s", (int) $pa['id'], $goal['uuid'])) >= 4
	&& ! (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('activity_events') . ' WHERE project_id = %d AND meta LIKE %s', (int) $pa['id'], '%rozmowa%')));

/*--- Sprzątanie ---*/
foreach ($tmpFiles as $tmp) {
	if (is_file($tmp)) {
		unlink($tmp);
	}
}

if (! $keep) {
	foreach ([$pa, $pb] as $project) {
		$pid = (int) $project['id'];
		$snapshotIds = $wpdb->get_col($wpdb->prepare('SELECT id FROM ' . Tables::name('knowledge_snapshots') . ' WHERE project_id = %d', $pid));

		foreach ($snapshotIds as $sid) {
			$wpdb->delete(Tables::name('knowledge_snapshot_items'), ['snapshot_id' => (int) $sid]);
		}

		foreach (['knowledge_items', 'knowledge_revisions', 'knowledge_source_refs', 'knowledge_pending_edits', 'knowledge_snapshots', 'knowledge_conflicts', 'knowledge_dependencies', 'knowledge_change_events', 'stale_marks'] as $table) {
			$wpdb->delete(Tables::name($table), ['project_id' => $pid]);
		}
	}

	WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S04', ['launch' => false, 'return' => true]);
}

$failed = array_filter($results, fn ($r) => $r['status'] !== 'PASS');

foreach ($results as $r) {
	WP_CLI::log(sprintf('%s %s%s', $r['status'], $r['name'], $r['detail'] !== '' && $r['status'] !== 'PASS' ? ' — ' . $r['detail'] : ''));
}

if ($failed) {
	WP_CLI::error(sprintf('%d z %d testów FAIL', count($failed), count($results)));
}

WP_CLI::success(sprintf('%d testów PASS', count($results)));
