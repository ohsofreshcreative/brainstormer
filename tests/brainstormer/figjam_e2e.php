<?php

/**
 * Pomocnik round-tripu fixture (figjam_connector.mjs): strona aplikacji wywoływana z Node w osobnych procesach.
 * wp eval-file figjam_e2e.php setup <state.json> | export <state.json> <out.json> [file_key] | import <state.json> <in.json> [decisions-json] | cleanup
 * Dane syntetyczne (TEST-S07E2E…). Nic nie jest wysyłane do Figmy.
 */

use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Figjam\BoardExport;
use App\Brainstormer\Figjam\ImportService;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

[$cmd, $stateFile, $file, $extra] = array_pad($args ?? [], 4, '');
$user = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$out = fn (array $data) => WP_CLI::line(wp_json_encode($data, JSON_UNESCAPED_UNICODE));
$state = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : [];
$project = fn () => ProjectRepository::findByUuid($state['project']);
$session = fn () => DiscoveryService::find((int) $project()['id'], $state['session']);

switch ($cmd) {
	case 'setup':
		$p = ProjectService::create($user, ['name' => 'TEST-S07E2E Round-trip']);
		$s = DiscoveryService::create($user, $p, ['title' => 'Round-trip FigJam']);
		$sec = DiscoveryService::addSection($user, $p, $s, 'Cele', (int) DiscoveryService::find((int) $p['id'], $s['uuid'])['set_version']);
		$qs = [];
		foreach ([['Jakie są cele strony?', 'goals', $sec], ['Jakie KPI są mierzone?', 'goals', $sec], ['Kto jest decydentem?', 'audience', '']] as [$text, $cat, $section]) {
			$qs[] = DiscoveryService::addQuestion($user, $p, DiscoveryService::find((int) $p['id'], $s['uuid']), ['text' => $text, 'category' => $cat, 'section' => $section]);
		}
		$fresh = DiscoveryService::find((int) $p['id'], $s['uuid']);
		AnswerService::save($user, $p, $fresh, DiscoveryService::findQuestion((int) $p['id'], (int) $s['id'], $qs[2]), ['state' => 'answered', 'text' => 'Zarząd.', 'source' => 'client'], 0);
		DiscoveryService::approveSet($user, $p, $fresh, (int) $fresh['set_version']);
		file_put_contents($stateFile, wp_json_encode(['project' => $p['uuid'], 'session' => $s['uuid'], 'questions' => $qs]));
		$out(['ok' => true, 'questions' => $qs]);
		break;

	case 'export':
		$batch = BoardExport::create($user, $project(), $session(), $extra);
		file_put_contents($file, $batch['payload']);
		$out(['ok' => true, 'batch' => $batch['uuid'], 'sha256' => $batch['sha256']]);
		break;

	case 'answer':
		// Zmiana odpowiedzi w aplikacji między eksportami (konflikt po obu stronach).
		[$qUuid, $text] = json_decode($extra, true);
		$q = DiscoveryService::findQuestion((int) $project()['id'], (int) $session()['id'], $qUuid);
		AnswerService::save($user, $project(), $session(), $q, ['state' => 'answered', 'text' => $text, 'source' => 'internal'], (int) $q['answer_version']);
		$out(['ok' => true]);
		break;

	case 'import':
		try {
			$batch = ImportService::preview($user, $project(), $session(), (string) file_get_contents($file));
			$counts = $batch['plan_data']['counts'] ?? [];
			$decisions = $extra !== '' ? json_decode($extra, true) : [];
			$result = ImportService::apply($user, $project(), $session(), $batch, $decisions, (string) $batch['plan_hash']);
			$answers = [];
			foreach (DiscoveryService::questions((int) $session()['id']) as $q) {
				$answers[$q['uuid']] = ['text' => $q['answer_text'], 'version' => $q['answer_version'], 'source' => $q['answer_source'], 'question_version' => (int) $q['version']];
			}
			$out(['ok' => true, 'status' => $result['batch']['status'], 'noop' => $result['noop'], 'counts' => $counts, 'warnings' => array_column($batch['plan_data']['warnings'] ?? [], 'type'), 'answers' => $answers,
				'answer_rows' => (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT COUNT(*) FROM ' . Tables::name('discovery_answers') . ' WHERE session_id = %d', (int) $session()['id']))]);
		} catch (ValidationException $e) {
			$out(['ok' => false, 'error' => $e->errorCode, 'status' => $e->status]);
		}
		break;

	case 'cleanup':
		WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S07E2E', ['launch' => false, 'return' => true]);
		$out(['ok' => true]);
		break;

	default:
		WP_CLI::error('Nieznana komenda.');
}
