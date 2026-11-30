<?php

/**
 * Fixture etapu 10 dla testów HTTP i UI (syntetyczne dane, prefiks TEST-S10H).
 * wp eval-file marketing_fixture.php setup <state.json> | cleanup
 * Projekt bez raportu UX z częściową wiedzą bez baseline: hipoteza (odbiorcy), fakt (firma), brak (cele).
 * Dodatkowo raport UX w tym samym projekcie (sprawdzenie, że adres jednego typu nie otwiera drugiego).
 * Stan dokumentu: strategy_fixture.php state <state.json> <doc_uuid> (działa dla każdego projektu z pliku stanu).
 */

use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Projects\NoteService;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Support\Tables;

global $wpdb;
[$cmd, $stateFile] = array_pad($args ?? [], 2, '');
$user = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$viewer = (int) get_user_by('login', 'bstorm_test_viewer')->ID;

switch ($cmd) {
	case 'setup':
		$p = ProjectService::create($user, ['name' => 'TEST-S10H MKT A']);
		$pb = ProjectService::create($user, ['name' => 'TEST-S10H MKT B']);
		ProjectService::setMember($user, $p, $viewer, 'viewer');
		$pid = (int) $p['id'];
		$approve = function (array $project, array $item) use ($user) {
			KnowledgeService::review($user, $project, $item, 'approve', (int) KnowledgeRepository::find((int) $project['id'], $item['uuid'])['lock_version']);
		};
		NoteService::create($user, $p, ['title' => 'Notatka (syntetyczna)', 'body' => 'Firma działa od 2010 roku.']);
		$note = $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . Tables::name('project_notes') . ' WHERE project_id = %d ORDER BY id DESC LIMIT 1', $pid));
		$approve($p, KnowledgeService::create($user, $p, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent: dział zakupów', 'body' => 'Hipoteza syntetyczna.']));
		$approve($p, KnowledgeService::create($user, $p, ['type' => 'fact', 'category' => 'company', 'title' => 'Firma działa od 2010 roku', 'body' => 'Fakt syntetyczny.', 'refs' => ['note:' . $note]]));
		$approve($p, KnowledgeService::create($user, $p, ['type' => 'gap', 'category' => 'goals', 'title' => 'Brak danych o liczbie zapytań z WWW', 'body' => 'Do uzupełnienia.']));
		$snap = SnapshotService::create($user, $p, 'TEST-S10H snapshot');
		$approve($pb, KnowledgeService::create($user, $pb, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Wiedza B', 'body' => 'x']));
		$snapB = SnapshotService::create($user, $pb, 'TEST-S10H snapshot B');
		file_put_contents($stateFile, wp_json_encode(['project' => $p['uuid'], 'project_b' => $pb['uuid'], 'snapshot' => $snap['uuid'], 'snapshot_b' => $snapB['uuid']]));
		WP_CLI::success('ok');
		break;

	case 'ux':
		// Raport UX w projekcie A — tworzony po sprawdzeniu, że marketing powstaje bez UX
		$s = json_decode(file_get_contents($stateFile), true);
		$pid = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . Tables::name('projects') . ' WHERE uuid = %s', $s['project']));
		$project = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('projects') . ' WHERE id = %d', $pid), ARRAY_A);
		echo DocumentService::create($user, $project, $s['snapshot'], '', wp_generate_uuid4(), 'ux')['uuid'];
		break;

	case 'cleanup':
		WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S10H', ['launch' => false]);
		break;
}
