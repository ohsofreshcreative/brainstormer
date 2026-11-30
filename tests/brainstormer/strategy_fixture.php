<?php

/**
 * Fixture etapu 09 dla testów HTTP i UI (syntetyczne dane, prefiks TEST-S09H).
 * wp eval-file strategy_fixture.php setup <state.json> | state <state.json> <doc_uuid> | cleanup
 * Projekt tylko UX z małą wiedzą: fakt (cel, tytuł ze znacznikami HTML — test XSS), hipoteza (odbiorcy), brak.
 */

use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Projects\NoteService;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Support\Tables;

global $wpdb;
[$cmd, $stateFile, $extra] = array_pad($args ?? [], 3, '');
$user = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$viewer = (int) get_user_by('login', 'bstorm_test_viewer')->ID;

switch ($cmd) {
	case 'setup':
		$p = ProjectService::create($user, ['name' => 'TEST-S09H UX A']);
		$pb = ProjectService::create($user, ['name' => 'TEST-S09H UX B']);
		ProjectService::setMember($user, $p, $viewer, 'viewer');
		$pid = (int) $p['id'];
		$approve = function (array $project, array $item) use ($user) {
			KnowledgeService::review($user, $project, $item, 'approve', (int) KnowledgeRepository::find((int) $project['id'], $item['uuid'])['lock_version']);
		};
		NoteService::create($user, $p, ['title' => 'Notatka (syntetyczna)', 'body' => 'Cel: zapytania z WWW.']);
		$note = $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . Tables::name('project_notes') . ' WHERE project_id = %d ORDER BY id DESC LIMIT 1', $pid));
		$approve($p, KnowledgeService::create($user, $p, ['type' => 'fact', 'category' => 'goals', 'title' => 'Cel <img src=x onerror=alert(1)> zapytania', 'body' => 'Fakt syntetyczny.', 'refs' => ['note:' . $note]]));
		$approve($p, KnowledgeService::create($user, $p, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent: kierownik zakupów', 'body' => 'Hipoteza syntetyczna.']));
		$approve($p, KnowledgeService::create($user, $p, ['type' => 'gap', 'category' => 'audience', 'title' => 'Brak danych o ruchu mobilnym', 'body' => 'Do uzupełnienia.']));
		$snap = SnapshotService::create($user, $p, 'TEST-S09H snapshot');
		$approve($pb, KnowledgeService::create($user, $pb, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Wiedza B', 'body' => 'x']));
		$snapB = SnapshotService::create($user, $pb, 'TEST-S09H snapshot B');
		file_put_contents($stateFile, wp_json_encode(['project' => $p['uuid'], 'project_b' => $pb['uuid'], 'snapshot' => $snap['uuid'], 'snapshot_b' => $snapB['uuid']]));
		WP_CLI::success('ok');
		break;

	case 'state':
		$s = json_decode(file_get_contents($stateFile), true);
		$pid = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . Tables::name('projects') . ' WHERE uuid = %s', $s['project']));
		$doc = DocumentService::find($pid, $extra);
		echo wp_json_encode(['revision_no' => (int) ($doc['revision_no'] ?? 0), 'lock_version' => (int) ($doc['lock_version'] ?? 0), 'revisions' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('document_revisions') . ' WHERE document_id = %d', (int) ($doc['id'] ?? 0)))]);
		break;

	case 'cleanup':
		WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S09H', ['launch' => false]);
		break;
}
