<?php

/**
 * Fixture etapu 08 dla testów HTTP i UI (syntetyczne dane, prefiks TEST-S08H).
 * wp eval-file synthesis_fixture.php setup <state.json> | proposals <state.json> <run_uuid> | cleanup
 * Sesja 1 (w aplikacji) i sesja 2 (kopia, odpowiedź z importu FigJam) przeczą sobie w budżecie; puste pytanie,
 * „nie wiadomo”, ustalenie zespołu, odpowiedź z nieznanym źródłem zawierająca znaczniki HTML (test XSS).
 */

use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Synthesis\SynthesisService;

global $wpdb;
[$cmd, $stateFile, $extra] = array_pad($args ?? [], 3, '');
$user = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$viewer = (int) get_user_by('login', 'bstorm_test_viewer')->ID;

switch ($cmd) {
	case 'setup':
		$p = ProjectService::create($user, ['name' => 'TEST-S08H Synteza A']);
		$pb = ProjectService::create($user, ['name' => 'TEST-S08H Synteza B']);
		ProjectService::setMember($user, $p, $viewer, 'viewer');
		$pid = (int) $p['id'];
		$s1 = DiscoveryService::create($user, $p, ['title' => 'Warsztat 1']);
		$find = fn ($s) => DiscoveryService::find($pid, $s['uuid']);
		$qs = [];

		foreach ([['Jaki jest budżet projektu?', 'company'], ['Jakie są cele strony?', 'goals'], ['Kto podejmuje decyzję zakupową?', 'audience'], ['Jaki jest udział ruchu mobilnego?', 'audience'], ['Kto jest główną konkurencją?', 'competition'], ['Jaka jest propozycja wartości?', 'value']] as [$text, $cat]) {
			$qs[] = DiscoveryService::addQuestion($user, $p, $find($s1), ['text' => $text, 'category' => $cat]);
		}

		$q = fn ($s, $uuid) => DiscoveryService::findQuestion($pid, (int) $s['id'], $uuid);
		AnswerService::save($user, $p, $find($s1), $q($s1, $qs[0]), ['state' => 'answered', 'text' => '50 tys. zł', 'source' => 'client'], 0);
		AnswerService::save($user, $p, $find($s1), $q($s1, $qs[1]), ['state' => 'answered', 'text' => 'Więcej zapytań ofertowych z formularza.', 'source' => 'workshop'], 0);
		AnswerService::save($user, $p, $find($s1), $q($s1, $qs[3]), ['state' => 'unknown', 'text' => '', 'source' => 'workshop'], 0);
		AnswerService::save($user, $p, $find($s1), $q($s1, $qs[4]), ['state' => 'answered', 'text' => 'Firma Alfa (opinia zespołu).', 'source' => 'internal'], 0);
		$raw = function ($s, $uuid, $text, $source, $note = null, $batch = null) use ($wpdb, $pid, $user, $q) {
			$question = $q($s, $uuid);
			$wpdb->insert(Tables::name('discovery_answers'), ['uuid' => wp_generate_uuid4(), 'project_id' => $pid, 'session_id' => (int) $s['id'], 'question_id' => (int) $question['id'], 'version_no' => 1,
				'question_version' => (int) $question['version'], 'state' => 'answered', 'text' => $text, 'source' => $source, 'source_note' => $note, 'import_batch_id' => $batch, 'created_by' => $user, 'created_at' => current_time('mysql', true)]);
		};
		$raw($s1, $qs[5], 'Najszybsza wycena <img src=x onerror=alert(1)> w regionie.', 'legacy');
		$s2 = DiscoveryService::duplicate($user, $p, $find($s1), 'Warsztat 2 (FigJam)', false);
		$s2 = DiscoveryService::find($pid, $s2['uuid']);
		$copies = array_column(DiscoveryService::questions((int) $s2['id']), 'uuid', 'source_question_id');
		$raw($s2, $copies[$q($s1, $qs[0])['id']], '120 tys. zł', 'figjam', 'FigJam TESTs08Board01 · node 11:4', 999999);
		$state = ['project' => $p['uuid'], 'project_b' => $pb['uuid'], 'session' => $s1['uuid']];
		file_put_contents($stateFile, wp_json_encode($state));
		WP_CLI::line(wp_json_encode($state));
		break;

	case 'proposals':
		$state = json_decode(file_get_contents($stateFile), true);
		$p = ProjectRepository::findByUuid($state['project']);
		$run = SynthesisService::find((int) $p['id'], $extra);
		$out = [];

		foreach (SynthesisService::proposals((int) $p['id'], (int) $run['id']) as $prop) {
			$out[] = ['uuid' => $prop['uuid'], 'kind' => $prop['kind'], 'type' => $prop['type'], 'status' => $prop['status'], 'version' => $prop['version'], 'title' => $prop['title'], 'body' => $prop['body']];
		}

		WP_CLI::line(wp_json_encode($out, JSON_UNESCAPED_UNICODE));
		break;

	case 'cleanup':
		WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S08H', ['launch' => false, 'return' => true]);
		WP_CLI::line('ok');
		break;

	default:
		WP_CLI::error('Nieznana komenda.');
}
