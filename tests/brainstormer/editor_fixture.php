<?php

/**
 * Fixture etapu 11 dla testów HTTP i UI edytora (syntetyczne dane, prefiks TEST-S11H).
 * wp eval-file editor_fixture.php setup <state.json>        — projekt A (strategist + viewer) z pełnym raportem UX i marketingowym, projekt B
 * wp eval-file editor_fixture.php doc <state.json> <ux|marketing> — stan dokumentu z bazy (JSON: lock, rewizje, origin, treść)
 * wp eval-file editor_fixture.php touch <state.json> <ux|marketing> <tytuł> — druga sesja zapisuje dokument (EditorService, nowy tytuł)
 * wp eval-file editor_fixture.php knowledge <state.json>    — zmiana wspólnego faktu (znaczniki nieaktualności w obu raportach)
 * wp eval-file editor_fixture.php discovery <state.json>    — sesja Discovery z odpowiedzią (dla akcji „Generuj z Discovery”)
 * wp eval-file editor_fixture.php cleanup
 */

use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Projects\NoteService;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\DraftService;
use App\Brainstormer\Strategy\EditorService;
use App\Brainstormer\Support\Tables;

global $wpdb;
[$cmd, $stateFile, $arg1, $arg2] = array_pad($args ?? [], 4, '');
$user = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$viewer = (int) get_user_by('login', 'bstorm_test_viewer')->ID;
$project = function (string $uuid) use ($wpdb) {
	return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('projects') . ' WHERE uuid = %s', $uuid), ARRAY_A);
};
$state = fn () => json_decode((string) file_get_contents($stateFile), true);
$approve = function (array $p, array $item) use ($user) {
	KnowledgeService::review($user, $p, $item, 'approve', (int) KnowledgeRepository::find((int) $p['id'], $item['uuid'])['lock_version']);
};

switch ($cmd) {
	case 'setup':
		$p = ProjectService::create($user, ['name' => 'TEST-S11H Edytor A', 'brief' => 'Brief syntetyczny: strona B2B, cel — więcej zapytań ofertowych.']);
		$pb = ProjectService::create($user, ['name' => 'TEST-S11H Edytor B']);
		ProjectService::setMember($user, $p, $viewer, 'viewer');
		$pid = (int) $p['id'];
		NoteService::create($user, $p, ['title' => 'Notatka (syntetyczna)', 'body' => 'Cel: 40 zapytań z WWW miesięcznie.']);
		$note = $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . Tables::name('project_notes') . ' WHERE project_id = %d ORDER BY id DESC LIMIT 1', $pid));
		$fact = KnowledgeService::create($user, $p, ['type' => 'fact', 'category' => 'goals', 'title' => 'Baseline: 40 zapytań z WWW / mies.', 'body' => 'Fakt syntetyczny.', 'refs' => ['note:' . $note]]);
		$approve($p, $fact);
		$approve($p, KnowledgeService::create($user, $p, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent: dział zakupów', 'body' => 'Hipoteza syntetyczna.']));
		$snap = SnapshotService::create($user, $p, 'TEST-S11H snapshot');
		$approve($pb, KnowledgeService::create($user, $pb, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Wiedza B', 'body' => 'x']));
		SnapshotService::create($user, $pb, 'TEST-S11H snapshot B');
		$docs = [];

		foreach (['ux', 'marketing'] as $type) {
			$d = DocumentService::create($user, $p, $snap['uuid'], 'TEST-S11H ' . strtoupper($type), wp_generate_uuid4(), $type);
			DraftService::request($user, $p, $d, 'all', '', wp_generate_uuid4());

			while ($job = JobQueue::claim([GenerationService::JOB_TYPE], $pid)) {
				Worker::dispatch($job);
			}

			$d = DocumentService::find($pid, $d['uuid']);
			DraftService::accept($user, $p, $d, DraftService::proposals($pid, $d, null, 'pending'));
			$docs[$type] = $d['uuid'];
		}

		file_put_contents($stateFile, wp_json_encode(['project' => $p['uuid'], 'project_b' => $pb['uuid'], 'ux' => $docs['ux'], 'marketing' => $docs['marketing'], 'fact' => $fact['uuid'], 'note' => $note]));
		WP_CLI::success('ok');
		break;

	case 'doc':
		$s = $state();
		$p = $project($s['project']);
		$d = DocumentService::find((int) $p['id'], $s[$arg1]);
		$count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('document_revisions') . ' WHERE document_id = %d', (int) $d['id']));
		echo wp_json_encode(['uuid' => $d['uuid'], 'lock' => (int) $d['lock_version'], 'revision' => (int) $d['revision_no'], 'revisions' => $count, 'origin' => $d['revision_origin'], 'title' => $d['content']['title'], 'content' => $d['content']], JSON_UNESCAPED_UNICODE) . "\n";
		break;

	case 'touch':
		$s = $state();
		$p = $project($s['project']);
		$d = DocumentService::find((int) $p['id'], $s[$arg1]);
		$c = $d['content'];
		$c['title'] = $arg2;
		echo EditorService::save($user, $p, $d, $c, (int) $d['lock_version'])['status'] . "\n";
		break;

	case 'knowledge':
		$s = $state();
		$p = $project($s['project']);
		$item = KnowledgeRepository::find((int) $p['id'], $s['fact']);
		KnowledgeService::update($user, $p, $item, ['type' => 'fact', 'category' => 'goals', 'title' => 'Baseline: 44 zapytania z WWW / mies.', 'body' => 'Korekta (syntetyczne).', 'confidence' => '', 'refs' => ['note:' . $s['note']], 'change_note' => 'Korekta', 'evidence_note' => '', 'base_revision' => $item['revision_no']], (int) $item['lock_version']);
		$approve($p, KnowledgeRepository::find((int) $p['id'], $s['fact']));
		WP_CLI::success('ok');
		break;

	case 'discovery':
		$s = $state();
		$p = $project($s['project']);
		$session = DiscoveryService::create($user, $p, ['title' => 'TEST-S11H warsztat']);
		$q = DiscoveryService::addQuestion($user, $p, $session, ['text' => 'Co utrudnia kontakt?', 'category' => 'audience'], 'manual', null, (int) $session['set_version']);
		$session = DiscoveryService::find((int) $p['id'], $session['uuid']);
		AnswerService::save($user, $p, $session, DiscoveryService::findQuestion((int) $p['id'], (int) $session['id'], $q), ['state' => 'answered', 'text' => 'Formularz jest za długi (synt.).', 'source' => 'client'], 0);
		WP_CLI::success('ok');
		break;

	case 'cleanup':
		WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S11H', ['launch' => false]);
		break;
}
