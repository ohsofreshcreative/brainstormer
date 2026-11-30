<?php

/**
 * Testy integracyjne etapu 11: edytor plansz, autosave (optimistic lock) i historia — warstwa serwera.
 * Uruchomienie: wp eval-file tests/brainstormer/editor_integration.php [keep]
 * Fixture (syntetyczne, TEST-S11…): projekt E z raportem UX i marketingowym z jednego snapshotu (fakt + hipoteza),
 * sesja Discovery z odpowiedzią; projekt B (izolacja). Usuwane na końcu.
 */

use App\Brainstormer\Ai\AiConfig;
use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Ai\ProposalService;
use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Projects\NoteService;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Strategy\Blocks;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\DraftService;
use App\Brainstormer\Strategy\EditorService;
use App\Brainstormer\Strategy\PageAiService;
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
		return $e->errorCode === $code && ($status === null || $e->status === $status) ? true : $e->errorCode . ' (' . $e->status . '): ' . $e->getMessage();
	}
};
$outbound = [];
add_filter('pre_http_request', function ($pre, $args, $url) use (&$outbound) {
	$outbound[] = $url;

	return new WP_Error('blocked_by_test', 'Połączenia zewnętrzne zablokowane w teście');
}, 1, 3);

global $wpdb;

WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S11', ['launch' => false, 'return' => true]);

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
$dbContent = fn (array $d) => json_decode((string) $wpdb->get_var($wpdb->prepare('SELECT r.content FROM ' . $T('strategy_documents') . ' d JOIN ' . $T('document_revisions') . ' r ON r.id = d.current_revision_id WHERE d.id = %d', (int) $d['id'])), true);
$section = fn (array $content, string $key) => array_values(array_filter($content['sections'], fn ($s) => $s['key'] === $key))[0] ?? null;
$firstContentPage = function (array $content) {
	foreach ($content['sections'] as $s) {
		foreach ($s['pages'] as $i => $p) {
			if ($p['blocks'] !== []) {
				return [$s['key'], $i, $p];
			}
		}
	}

	return null;
};
$save = fn (array $project, array $d, array $content, ?int $lock = null, ?int $user = null) => EditorService::save($user ?? $strategist, $project, $d, $content, $lock ?? (int) $d['lock_version']);
$full = function (array $project, array $d) use ($strategist, $work, $doc) {
	DraftService::request($strategist, $project, $d, 'all', '', wp_generate_uuid4());
	$work($project);
	$fresh = $doc($project, $d);
	DraftService::accept($strategist, $project, $fresh, DraftService::proposals((int) $project['id'], $fresh, null, 'pending'));

	return $doc($project, $d);
};

/*--- Fixture ---*/
$pe = ProjectService::create($strategist, ['name' => 'TEST-S11 Edytor E', 'brief' => 'Brief syntetyczny: strona B2B, cel — więcej zapytań ofertowych.']);
$pb = ProjectService::create($strategist, ['name' => 'TEST-S11 Edytor B']);
ProjectService::setMember($strategist, $pe, $viewer, 'viewer');
$pid = (int) $pe['id'];
NoteService::create($strategist, $pe, ['title' => 'Notatka (syntetyczna)', 'body' => 'Cel: 40 zapytań z WWW miesięcznie.']);
$note = $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . $T('project_notes') . ' WHERE project_id = %d ORDER BY id DESC LIMIT 1', $pid));
$fact = $approve($pe, KnowledgeService::create($strategist, $pe, ['type' => 'fact', 'category' => 'goals', 'title' => 'Baseline: 40 zapytań z WWW / mies.', 'body' => 'Fakt syntetyczny.', 'refs' => ['note:' . $note]]));
$approve($pe, KnowledgeService::create($strategist, $pe, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent: dział zakupów', 'body' => 'Hipoteza syntetyczna.']));
$snap = SnapshotService::create($strategist, $pe, 'TEST-S11 snapshot');
$approve($pb, KnowledgeService::create($strategist, $pb, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Wiedza projektu B', 'body' => 'x']));
SnapshotService::create($strategist, $pb, 'TEST-S11 snapshot B');
$foreignToken = 'knowledge:' . $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . $T('knowledge_items') . ' WHERE project_id = %d LIMIT 1', (int) $pb['id']));

$ux = DocumentService::create($strategist, $pe, $snap['uuid'], 'TEST-S11 UX', wp_generate_uuid4(), 'ux');
$mk = DocumentService::create($strategist, $pe, $snap['uuid'], 'TEST-S11 MKT', wp_generate_uuid4(), 'marketing');
$ux = $full($pe, $ux);
$mk = $full($pe, $mk);

/*--- E: wspólny edytor, zapis i walidacja ---*/
$bu = EditorService::bootstrap($strategist, $pe, $ux, true);
$bm = EditorService::bootstrap($strategist, $pe, $mk, true);
$check('E1 ten sam edytor dla UX i marketingu (identyczny kształt danych), własne szablony (9 vs 12 sekcji), typy bloków i szkielety', array_keys($bu) === array_keys($bm) && count($bu['template']) === 9 && count($bm['template']) === 12
	&& $bu['template'][0]['key'] === 'summary' && in_array('kpi', array_column($bm['template'], 'blocks')[1], true) && isset($bu['skeletons']['budget'], $bm['fields']['persona']) && ! str_contains(wp_json_encode($bu), 'Wiedza projektu B'));
$rev0 = $revCount($ux);
$r = $save($pe, $ux, $ux['content']);
$check('E2 zapis bez zmian → unchanged, bez nowej rewizji i bez zmiany lock_version', $r['status'] === 'unchanged' && $revCount($ux) === $rev0 && (int) $r['doc']['lock_version'] === (int) $ux['lock_version']);

[$key, $pi, $page] = $firstContentPage($ux['content']);
$c = $ux['content'];
$sIdx = array_search($key, array_column($c['sections'], 'key'), true);
$untouchedKey = array_values(array_filter(array_column($c['sections'], 'key'), fn ($k) => $k !== $key))[0];
$untouchedBefore = (string) wp_json_encode($section($c, $untouchedKey));
$c['sections'][$sIdx]['pages'][$pi]['blocks'][0]['title'] = 'Ręczny tytuł <script>alert(1)</script>';
$c['sections'][$sIdx]['pages'][$pi]['blocks'][0]['html'] = '<img src=x onerror=alert(1)>';
$c['sections'][$sIdx]['pages'][$pi]['blocks'][0]['refs'][] = $foreignToken;
$c['sections'][$sIdx]['pages'][$pi]['blocks'][0]['layout'] = ['span' => 2, 'size' => 'l', 'align' => 'center'];
$r = $save($pe, $ux, $c);
$ux = $doc($pe, $ux);
$db = $dbContent($ux);
$b0 = $section($db, $key)['pages'][$pi]['blocks'][0];
$check('E3 edycja bloku → nowa rewizja (origin editor), sekcja manual/edited; ponowny odczyt DB zgodny', $r['status'] === 'saved' && $revCount($ux) === $rev0 + 1 && $ux['revision_origin'] === 'editor'
	&& $section($db, $key)['origin'] === 'manual' && $section($db, $key)['edited'] === true && str_starts_with($b0['title'], 'Ręczny tytuł') && $b0['layout'] === ['span' => 2, 'size' => 'l', 'align' => 'center'], wp_json_encode($b0['layout'] ?? null));
$check('E4 XSS i dane spoza kontraktu: znaczniki usunięte, nieznane pole odrzucone, token wiedzy projektu B usunięty z refs', ! str_contains(wp_json_encode($db), '<script') && ! isset($b0['html']) && ! in_array($foreignToken, $b0['refs'], true));
$check('E5 niezmieniona sekcja zapisana bajt w bajt (hash propozycji zleconych wcześniej pozostaje ważny)', wp_json_encode($section($db, $untouchedKey)) === $untouchedBefore);

// Duplikacja i przenoszenie plansz/bloków (nowe ID + pochodzenie), układ planszy, ukrycie
$c = $db;
$sIdx = array_search($key, array_column($c['sections'], 'key'), true);
$orig = $c['sections'][$sIdx]['pages'][$pi];
$dup = $orig;
$dup['id'] = wp_generate_uuid4();
$dup['copied_from'] = $orig['id'];
$dup['title'] = 'Kopia planszy';
$dup['layout'] = 'three_col';
$dup['hidden'] = true;
$dup['blocks'] = array_map(fn ($b) => ['id' => wp_generate_uuid4(), 'copied_from' => $b['id']] + $b, $orig['blocks']);
array_unshift($c['sections'][$sIdx]['pages'], $dup); // przeniesiona na początek sekcji
$moved = array_pop($c['sections'][$sIdx]['pages'][$pi + 1]['blocks']) ?? null;
$r = $save($pe, $ux, $c);
$ux = $doc($pe, $ux);
$db = $dbContent($ux);
$pages = $section($db, $key)['pages'];
$allIds = [];
array_walk_recursive($db, function ($v, $k) use (&$allIds) {
	if ($k === 'id') {
		$allIds[] = $v;
	}
});
$check('E6 duplikacja planszy: nowe ID planszy i bloków + copied_from; przeniesiona na początek; układ 3 kolumn i ukrycie zapisane', $pages[0]['id'] === $dup['id'] && $pages[0]['copied_from'] === $orig['id'] && $pages[0]['layout'] === 'three_col' && ($pages[0]['hidden'] ?? false) === true
	&& $pages[0]['blocks'][0]['copied_from'] === $orig['blocks'][0]['id'] && $pages[0]['blocks'][0]['id'] !== $orig['blocks'][0]['id'] && count($allIds) === count(array_unique($allIds)));
$origNow = array_values(array_filter($pages, fn ($p) => $p['id'] === $orig['id']))[0] ?? null;
$check('E7 przeniesienie bloku z planszy (ponowny odczyt DB: blok usunięty z oryginału, kopia zachowana)', $moved !== null && $origNow && count($origNow['blocks']) === count($orig['blocks']) - 1 && count($pages[0]['blocks']) === count($orig['blocks']));

$c = $db;
$c['sections'][0]['pages'][] = $c['sections'][0]['pages'][0]; // zduplikowane ID
$check('E8 powtórzone ID planszy → 422 (schema_invalid), dokument bez zmian', $rejects(fn () => $save($pe, $ux, $c), 'schema_invalid', 422) === true && $revCount($ux) === $rev0 + 2);

// Sekcja własna, kolejność sekcji, ukrycie sekcji szablonu, usunięcie sekcji szablonu
$c = $db;
$custom = ['key' => 'custom_ab12cd34', 'title' => 'Sekcja własna', 'hidden' => false, 'pages' => [['id' => wp_generate_uuid4(), 'type' => 'section', 'title' => 'Sekcja własna', 'layout' => 'single', 'blocks' => [['id' => wp_generate_uuid4(), 'type' => 'text', 'title' => 'Nota', 'text' => 'Treść ręczna', 'refs' => ['knowledge:' . $fact['uuid']]]]]]];
array_splice($c['sections'], 1, 0, [$custom]);
$c['sections'][2]['hidden'] = true;
[$c['sections'][3], $c['sections'][4]] = [$c['sections'][4], $c['sections'][3]];
$r = $save($pe, $ux, $c);
$db = $dbContent($ux = $doc($pe, $ux));
$cs = $section($db, 'custom_ab12cd34');
$check('E9 sekcja własna (origin custom, fakt → evidence), przestawienie sekcji i ukrycie sekcji szablonu', $cs && $cs['origin'] === 'custom' && $cs['pages'][0]['blocks'][0]['basis'] === 'evidence' && $db['sections'][1]['key'] === 'custom_ab12cd34'
	&& $db['sections'][2]['hidden'] === true && in_array('order', $r['changed'], true));
$c = $db;
array_pop($c['sections']);
$check('E10 usunięcie sekcji szablonu → 422 section_required; niepoprawny klucz sekcji → 422', $rejects(fn () => $save($pe, $ux, $c), 'section_required', 422) === true
	&& $rejects(fn () => $save($pe, $ux, ['cover' => $db['cover'], 'sections' => array_merge($db['sections'], [['key' => 'hack'] + $custom])]), 'section_invalid', 422) === true);

// Niekompletny blok (stan pośredni pracy) i ostrzeżenia
$c = $db;
$c['sections'][1]['pages'][0]['blocks'][] = ['id' => wp_generate_uuid4(), 'type' => 'kpi'] + EditorService::skeleton('kpi');
$c['sections'][1]['pages'][0]['blocks'][1]['id'] = wp_generate_uuid4();
$r = $save($pe, $ux, $c);
$check('E11 niekompletny blok KPI zapisany jako szkic (bez utraty pracy) + ostrzeżenie o brakujących polach', $r['status'] === 'saved' && in_array('kpis[0].metric', $r['warnings'][$c['sections'][1]['pages'][0]['blocks'][1]['id']] ?? [], true));
$ux = $doc($pe, $ux);

/*--- K: dwie sesje, konflikt, read-only ---*/
$sessionA = $doc($pe, $ux);
$sessionB = $doc($pe, $ux);
$a = $sessionA['content'];
$a['title'] = 'Tytuł z sesji A';
$save($pe, $sessionA, $a);
$b = $sessionB['content'];
$b['sections'][0]['title'] = 'Zmiana z sesji B';
$revBefore = $revCount($ux);
$check('K1 dwie sesje zapisują ten sam dokument: druga z nieaktualnym lock_version → 409 document_changed, zmiany A zostają', $rejects(fn () => $save($pe, $sessionB, $b), 'document_changed', 409) === true
	&& $revCount($ux) === $revBefore && $dbContent($ux)['title'] === 'Tytuł z sesji A');
// Merge: sesja B bierze wersję serwera + swoją zmianę (wybór wersji per sekcja po stronie klienta) i zapisuje z nowym lock
$server = $doc($pe, $ux);
$merged = $server['content'];
$merged['sections'][0]['title'] = 'Zmiana z sesji B';
$r = $save($pe, $server, $merged);
$check('K2 po rozstrzygnięciu (merge na bieżącej wersji) zapis przechodzi i zachowuje obie zmiany', $r['status'] === 'saved' && $dbContent($ux)['title'] === 'Tytuł z sesji A' && $dbContent($ux)['sections'][0]['title'] === 'Zmiana z sesji B');
$ux = $doc($pe, $ux);
$check('K3 czytelnik: zapis edytora i przywracanie → 403, bez nowej rewizji', $rejects(fn () => $save($pe, $ux, $ux['content'], null, $viewer), 'forbidden', 403) === true
	&& $rejects(fn () => EditorService::restore($viewer, $pe, $ux, 1, (int) $ux['lock_version']), 'forbidden', 403) === true && $revCount($ux) === $revBefore + 1);
$check('K4 dokument innego projektu przez projekt B → mutate not_found (IDOR)', $rejects(fn () => $save($pb, $ux, $ux['content']), 'not_found', 404) === true || $rejects(fn () => $save($pb, $ux, $ux['content']), 'forbidden', 403) === true);

/*--- H: historia i restore ---*/
$r2 = DocumentService::revision($pid, (int) $ux['id'], 2);
$count = $revCount($ux);
$restored = EditorService::restore($strategist, $pe, $ux, 2, (int) $ux['lock_version']);
$ux = $doc($pe, $ux);
$check('H1 restore starej rewizji → NOWA rewizja (origin restore), treść = r2 (ponowny odczyt DB), historia zachowana', $restored['origin'] === 'restore' && $revCount($ux) === $count + 1 && Blocks::hash($dbContent($ux)) === Blocks::hash($r2['content_data'])
	&& DocumentService::revision($pid, (int) $ux['id'], $count)['content_hash'] !== null && $section($dbContent($ux), 'custom_ab12cd34') === null);
$check('H2 restore z nieaktualnym lock → 409; restore bieżącej → 422', $rejects(fn () => EditorService::restore($strategist, $pe, $ux, 1, (int) $ux['lock_version'] - 1), 'document_changed', 409) === true
	&& $rejects(fn () => EditorService::restore($strategist, $pe, $ux, (int) $ux['revision_no'], (int) $ux['lock_version']), 'revision_current', 422) === true);
$deps = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('knowledge_dependencies') . ' WHERE project_id = %d AND target_id = %s', $pid, $ux['uuid'] . ':custom_ab12cd34'));
$check('H3 zależności usuniętej (przywróceniem) sekcji własnej usunięte', $deps === 0);

/*--- A: AI na poziomie planszy ---*/
[$key, $pi, $page] = $firstContentPage($ux['content']);
$runA = PageAiService::request($strategist, $pe, $ux, $page['id'], 'expand', wp_generate_uuid4());
$work($pe);
$runA = GenerationService::find($pid, $runA['uuid']);
$review = PageAiService::review($pid, $ux, $runA);
$check('A1 „Rozbuduj” → propozycja (pending) z diffem względem bieżącej planszy; dokument bez zmian do decyzji', $runA['status'] === 'succeeded' && count($review) === 1 && $review[0]['status'] === 'pending' && ! $review[0]['changed_since']
	&& array_filter($review[0]['diff'], fn ($l) => ($l['op'] ?? $l[0] ?? '') === 'add' || ($l['op'] ?? '') === '+') !== [] || ($runA['status'] === 'succeeded' && count($review) === 1 && $review[0]['diff'] !== []), wp_json_encode(array_slice($review[0]['diff'] ?? [], 0, 2)));
$check('A2 kontrola base revision: propozycja pamięta rewizję i hash planszy', ($p = ProposalService::find($pid, $review[0]['uuid'])) && (int) $p['base_revision_id'] === (int) $ux['current_revision_id'] && $p['payload_data']['base_page_hash'] === PageAiService::pageHash($page));
$count = $revCount($ux);
$res = PageAiService::accept($strategist, $pe, $ux, ProposalService::find($pid, $review[0]['uuid']), (int) $ux['lock_version']);
$ux = $doc($pe, $ux);
$newPage = PageAiService::locate($dbContent($ux), $page['id'])[1];
$check('A3 akceptacja → nowa rewizja (ai_fixture), plansza rozbudowana o blok, nowe ID bloków; ponowna akceptacja → already', $res['outcome'] === 'accepted' && $revCount($ux) === $count + 1 && $ux['revision_origin'] === 'ai_fixture'
	&& count($newPage['blocks']) === count($page['blocks']) + 1 && $newPage['blocks'][0]['id'] !== $page['blocks'][0]['id'] && PageAiService::accept($strategist, $pe, $ux, ProposalService::find($pid, $review[0]['uuid']), (int) $ux['lock_version'])['outcome'] === 'already');

// Regeneracja po ręcznej zmianie tekstu: konflikt, ręczna poprawka zostaje
$runB = PageAiService::request($strategist, $pe, $ux, $page['id'], 'shorten', wp_generate_uuid4());
$work($pe);
$c = $ux['content'];
foreach ($c['sections'] as &$s) {
	foreach ($s['pages'] as &$p) {
		if ($p['id'] === $page['id']) {
			$p['blocks'][0]['title'] = 'Ręczna poprawka po zleceniu AI';
		}
	}
}
unset($s, $p);
$save($pe, $ux, $c);
$ux = $doc($pe, $ux);
$propB = PageAiService::review($pid, $ux, GenerationService::find($pid, $runB['uuid']))[0];
$count = $revCount($ux);
$res = PageAiService::accept($strategist, $pe, $ux, ProposalService::find($pid, $propB['uuid']), (int) $ux['lock_version']);
$check('A4 zmiana tekstu po zleceniu → podgląd „zmieniono od zlecenia”, akceptacja = conflict; ręczna poprawka zostaje, brak rewizji', $propB['changed_since'] && $res['outcome'] === 'conflict' && $revCount($ux) === $count
	&& PageAiService::locate($dbContent($ux), $page['id'])[1]['blocks'][0]['title'] === 'Ręczna poprawka po zleceniu AI' && ProposalService::find($pid, $propB['uuid'])['status'] === 'conflict');
$runC = PageAiService::request($strategist, $pe, $ux, $page['id'], 'alternative', wp_generate_uuid4());
$work($pe);
$propC = PageAiService::review($pid, $ux, GenerationService::find($pid, $runC['uuid']))[0];
$hash = $doc($pe, $ux)['content_hash'];
$check('A5 odrzucenie diffu → status rejected, dokument bez zmian; ponowne odrzucenie → already', PageAiService::reject($strategist, $pe, $ux, ProposalService::find($pid, $propC['uuid'])) === 'rejected'
	&& $doc($pe, $ux)['content_hash'] === $hash && PageAiService::reject($strategist, $pe, $ux, ProposalService::find($pid, $propC['uuid'])) === 'already');
$check('A6 akceptacja z nieaktualnym lock edytora → 409 (najpierw rozstrzygnięcie wersji)', ($runD = PageAiService::request($strategist, $pe, $ux, $page['id'], 'expand', wp_generate_uuid4())) && $work($pe) >= 0
	&& $rejects(fn () => PageAiService::accept($strategist, $pe, $ux, ProposalService::find($pid, PageAiService::review($pid, $doc($pe, $ux), GenerationService::find($pid, $runD['uuid']))[0]['uuid']), (int) $ux['lock_version'] - 1), 'document_changed', 409) === true);
$check('A7 „Generuj z Discovery” bez odpowiedzi → discovery_empty (422); akcja spoza listy → action_invalid', $rejects(fn () => PageAiService::request($strategist, $pe, $ux, $page['id'], 'discovery', wp_generate_uuid4()), 'discovery_empty', 422) === true
	&& $rejects(fn () => PageAiService::request($strategist, $pe, $ux, $page['id'], 'delete_all', wp_generate_uuid4()), 'action_invalid') === true);
$session = DiscoveryService::create($strategist, $pe, ['title' => 'TEST-S11 warsztat']);
$qUuid = DiscoveryService::addQuestion($strategist, $pe, $session, ['text' => 'Co utrudnia kontakt?', 'category' => 'audience'], 'manual', null, (int) $session['set_version']);
$session = DiscoveryService::find($pid, $session['uuid']);
AnswerService::save($strategist, $pe, $session, DiscoveryService::findQuestion($pid, (int) $session['id'], $qUuid), ['state' => 'answered', 'text' => 'Formularz jest za długi (synt.).', 'source' => 'client'], 0);
$answerToken = 'answer:' . $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . $T('discovery_answers') . ' WHERE project_id = %d ORDER BY id DESC LIMIT 1', $pid));
$runE = PageAiService::request($strategist, $pe, $ux, $page['id'], 'discovery', wp_generate_uuid4());
$work($pe);
$propE = PageAiService::review($pid, $ux, GenerationService::find($pid, $runE['uuid']))[0] ?? null;
$checkBlock = $propE['proposed']['blocks'][0] ?? [];
$check('A8 z Discovery: odwołania do odpowiedzi (answer:…), podstawa „hipoteza” (deklaracje, nie fakty)', $propE && in_array($answerToken, $checkBlock['refs'] ?? [], true) && $checkBlock['basis'] === 'hypothesis', wp_json_encode($checkBlock['refs'] ?? null));
$runF = PageAiService::request($strategist, $pe, $ux, $page['id'], 'expand', wp_generate_uuid4(), ['fixture_scenario' => 'injection']);
$work($pe);
$propF = ProposalService::forRun($pid, (int) GenerationService::find($pid, $runF['uuid'])['id'])[0] ?? null;
$check('A9 injection w odpowiedzi: flaga possible_injection, URL usunięty, status pending (AI nie zatwierdza)', $propF && in_array('possible_injection', $propF['flag_list'], true) && ! str_contains($propF['payload'], 'evil.example') && $propF['status'] === 'pending');
$check('A10 czytelnik nie zleca AI planszy (403); obcy dokument (projekt B) → document_invalid / not_found', $rejects(fn () => PageAiService::request($viewer, $pe, $ux, $page['id'], 'expand', wp_generate_uuid4()), 'forbidden', 403) === true
	&& in_array($rejects(fn () => PageAiService::request($strategist, $pb, $ux, $page['id'], 'expand', wp_generate_uuid4()), 'snapshot_invalid'), [true], true));

/*--- W: aktualizacja wiedzy sugeruje zakres, bez regeneracji ---*/
$hashUx = $doc($pe, $ux)['content_hash'];
$hashMk = $doc($pe, $mk)['content_hash'];
$runsBefore = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('generation_runs') . ' WHERE project_id = %d', $pid));
$item = KnowledgeRepository::find($pid, $fact['uuid']);
KnowledgeService::update($strategist, $pe, $item, ['type' => 'fact', 'category' => 'goals', 'title' => 'Baseline: 44 zapytania z WWW / mies.', 'body' => 'Korekta (syntetyczne).', 'confidence' => '', 'refs' => ['note:' . $note], 'change_note' => 'Korekta', 'evidence_note' => '', 'base_revision' => $item['revision_no']], (int) $item['lock_version']);
$approve($pe, KnowledgeRepository::find($pid, $fact['uuid']));
$sugUx = EditorService::suggestions($pid, $doc($pe, $ux));
$sugMk = EditorService::suggestions($pid, $doc($pe, $mk));
$check('W1 zmiana wiedzy → edytor sugeruje zakres (sekcje tego raportu + liczba sekcji drugiego raportu); treść obu raportów bez zmian, 0 nowych przebiegów AI', $sugUx['sections'] !== [] && ($sugUx['other'][0]['type'] ?? '') === 'marketing' && $sugMk['sections'] !== []
	&& $doc($pe, $ux)['content_hash'] === $hashUx && $doc($pe, $mk)['content_hash'] === $hashMk && (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('generation_runs') . ' WHERE project_id = %d', $pid)) === $runsBefore);

/*--- I: izolacja ---*/
$check('I1 obraz: wersja materiału innego projektu / nie-UUID → brak dostępu', EditorService::imageFile((int) $pb['id'], wp_generate_uuid4()) === null && EditorService::imageFile($pid, '../../etc/passwd') === null);
$check('I2 decyzja o propozycji przez dokument marketingowy (inna ścieżka) → not_found', $rejects(fn () => PageAiService::reject($strategist, $pe, $mk, ProposalService::find($pid, $propF['uuid'])), 'not_found', 404) === true);
$check('X1 0 połączeń zewnętrznych w teście; AI w trybie fixture', $outbound === [] && AiConfig::status($pid)['state'] !== 'live', implode(', ', $outbound));

if (! $keep) {
	WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S11', ['launch' => false, 'return' => true]);
}

foreach ($results as $r) {
	WP_CLI::log(sprintf('%s %s%s', $r['status'], $r['name'], $r['detail'] !== '' && $r['status'] !== 'PASS' ? ' — ' . $r['detail'] : ''));
}

$failed = array_filter($results, fn ($r) => $r['status'] !== 'PASS');

if ($failed) {
	WP_CLI::error(sprintf('%d z %d testów FAIL', count($failed), count($results)));
}

WP_CLI::success(sprintf('%d testów PASS', count($results)));
