<?php

/**
 * Pomiar etapu 13 na syntetycznym datasecie (prefiks TEST-S13P): 10 projektów, 50 źródeł (TXT, parser w jobie),
 * 2 dokumenty × 30 plansz (UX + marketing), 100 odpowiedzi Discovery.
 * wp eval-file perf_dataset.php setup <state.json> <katalog fixture> | measure <state.json> <wynik.json> | cleanup
 * Liczba zapytań = przyrost $wpdb->num_queries, czasy = mediana z 5 powtórzeń (ms). Nic nie jest wysyłane na zewnątrz.
 */

use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Export\ExportService;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Sources\SourceRepository;
use App\Brainstormer\Sources\SourceService;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\DraftService;
use App\Brainstormer\Strategy\EditorService;
use App\Brainstormer\Synthesis\SynthesisService;

add_filter('pre_http_request', fn () => new WP_Error('blocked_by_test', 'Połączenia zewnętrzne zablokowane w teście'), 1);

global $wpdb;
[$cmd, $stateFile, $extra] = array_pad($args ?? [], 3, '');
$strategist = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$work = function (int $projectId, array $types) {
	$n = 0;

	while ($job = JobQueue::claim($types, $projectId)) {
		Worker::dispatch($job, microtime(true) + 60);
		$n++;
	}

	return $n;
};
$ms = fn (float $t0) => round((microtime(true) - $t0) * 1000, 1);
// Mediana czasu i liczba zapytań jednego wywołania (zapytania z pierwszego przebiegu, bez cache obiektów WP dla danych bstorm)
$measure = function (callable $fn, int $runs = 5) use ($wpdb, $ms) {
	$times = [];
	$queries = null;

	for ($i = 0; $i < $runs; $i++) {
		$q0 = $wpdb->num_queries;
		$t0 = microtime(true);
		$result = $fn();
		$times[] = $ms($t0);
		$queries ??= $wpdb->num_queries - $q0;
	}

	sort($times);

	return ['ms_median' => $times[intdiv(count($times), 2)], 'ms_max' => max($times), 'queries' => $queries, 'rows' => is_array($result) ? count($result) : null];
};

switch ($cmd) {
	case 'setup':
		WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S13P', ['launch' => false, 'return' => true]);
		$t = [];
		$t0 = microtime(true);
		$projects = [];

		for ($i = 1; $i <= 10; $i++) {
			$projects[] = ProjectService::create($strategist, ['name' => sprintf('TEST-S13P Projekt %02d', $i), 'brief' => 'Brief syntetyczny (pomiar).', 'industry' => $i % 2 ? 'Produkcja' : 'Usługi']);
		}

		$t['create_10_projects_ms'] = $ms($t0);
		$parse = [];
		$base = (string) file_get_contents(rtrim($extra, '/') . '/notes.txt');

		foreach ($projects as $pi => $p) {
			for ($j = 1; $j <= 5; $j++) {
				$tmp = wp_tempnam('perf.txt');
				file_put_contents($tmp, "Materiał syntetyczny {$pi}-{$j} (zażółć gęślą jaźń).\n\n" . str_repeat($base . "\n\n", 3));
				SourceService::upload($strategist, $p, ['tmp_name' => $tmp, 'name' => "material-{$pi}-{$j}.txt", 'error' => UPLOAD_ERR_OK], "TEST material {$pi}-{$j}", false);
				@unlink($tmp);
			}

			$t0 = microtime(true);
			$n = $work((int) $p['id'], [SourceService::JOB_TYPE]);
			$parse[] = $n ? $ms($t0) / $n : 0;
		}

		sort($parse);
		$t['parse_job_txt_ms_median'] = $parse[intdiv(count($parse), 2)];
		$main = $projects[0];
		$pid = (int) $main['id'];
		// 100 pytań i 100 odpowiedzi Discovery w jednej sesji
		$session = DiscoveryService::create($strategist, $main, ['title' => 'Warsztat pomiarowy']);
		$cats = ['goals', 'audience', 'company', 'competition', 'value'];
		$t0 = microtime(true);
		$qs = [];

		for ($i = 1; $i <= 100; $i++) {
			$qs[] = DiscoveryService::addQuestion($strategist, $main, DiscoveryService::find($pid, $session['uuid']), ['text' => "Pytanie pomiarowe {$i}: jaki jest stan obszaru {$i}?", 'category' => $cats[$i % 5]]);
		}

		$t['add_100_questions_ms'] = $ms($t0);
		$saves = [];
		$saveQueries = [];

		foreach ($qs as $i => $uuid) {
			$s = DiscoveryService::find($pid, $session['uuid']);
			$q = DiscoveryService::findQuestion($pid, (int) $s['id'], $uuid);
			$q0 = $wpdb->num_queries;
			$t0 = microtime(true);
			AnswerService::save($strategist, $main, $s, $q, ['state' => 'answered', 'text' => "Odpowiedź syntetyczna {$i}: obszar wymaga poprawy (dane fikcyjne).", 'source' => $i % 3 ? 'workshop' : 'client'], 0);
			$saves[] = $ms($t0);
			$saveQueries[] = $wpdb->num_queries - $q0;
		}

		sort($saves);
		$t['answer_save_ms_median'] = $saves[50];
		$t['answer_save_ms_p95'] = $saves[94];
		$t['answer_save_queries'] = max($saveQueries);
		// Synteza 100 odpowiedzi
		$q0 = $wpdb->num_queries;
		$t0 = microtime(true);
		$run = SynthesisService::build($strategist, $main, [], wp_generate_uuid4());
		$t['synthesis_100_answers_ms'] = $ms($t0);
		$t['synthesis_100_answers_queries'] = $wpdb->num_queries - $q0;
		$t['synthesis_proposals'] = count(SynthesisService::proposals($pid, (int) $run['id']));
		$item = KnowledgeService::create($strategist, $main, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Hipoteza pomiarowa', 'body' => 'Dane syntetyczne.']);
		KnowledgeService::review($strategist, $main, $item, 'approve', (int) KnowledgeRepository::find($pid, $item['uuid'])['lock_version']);
		$snap = SnapshotService::create($strategist, $main, 'TEST-S13P snapshot');
		$docs = [];

		foreach (['ux', 'marketing'] as $type) {
			$d = DocumentService::create($strategist, $main, $snap['uuid'], 'TEST-S13P ' . strtoupper($type), wp_generate_uuid4(), $type);
			$q0 = $wpdb->num_queries;
			$t0 = microtime(true);
			DraftService::request($strategist, $main, $d, 'all', '', wp_generate_uuid4());
			$work($pid, [GenerationService::JOB_TYPE]);
			$t["generate_all_{$type}_fixture_ms"] = $ms($t0);
			$t["generate_all_{$type}_fixture_queries"] = $wpdb->num_queries - $q0;
			$d = DocumentService::find($pid, $d['uuid']);
			DraftService::accept($strategist, $main, $d, DraftService::proposals($pid, $d, null, 'pending'));
			$d = DocumentService::find($pid, $d['uuid']);
			// Dobicie do 30 plansz: kopie istniejących plansz treści (nowe ID) w kolejnych sekcjach
			$c = $d['content'];
			$count = fn (array $c) => 1 + array_sum(array_map(fn ($s) => count($s['pages']), $c['sections']));
			$k = 0;

			while ($count($c) < 30) {
				$si = $k % count($c['sections']);
				$src = null;

				foreach ($c['sections'][$si]['pages'] as $pg) {
					if (($pg['type'] ?? '') === 'content') {
						$src = $pg;
					}
				}

				if ($src) {
					$src['id'] = wp_generate_uuid4();
					$src['title'] = ($src['title'] ?? 'Plansza') . ' (cd. ' . ($k + 1) . ')';
					$src['blocks'] = array_map(fn ($b) => ['id' => wp_generate_uuid4()] + $b, $src['blocks']);
					$c['sections'][$si]['pages'][] = $src;
				}

				$k++;

				if ($k > 400) {
					break;
				}
			}

			EditorService::save($strategist, $main, $d, $c, (int) $d['lock_version']);
			$docs[$type] = $d['uuid'];
		}

		file_put_contents($stateFile, wp_json_encode(['projects' => array_column($projects, 'uuid'), 'main' => $main['uuid'], 'session' => $session['uuid'], 'docs' => $docs, 'setup' => $t]));
		WP_CLI::line(wp_json_encode($t));
		break;

	case 'measure':
		$state = json_decode((string) file_get_contents($stateFile), true);
		$main = ProjectRepository::findByUuid($state['main']);
		$pid = (int) $main['id'];
		$session = DiscoveryService::find($pid, $state['session']);
		$r = ['dataset' => [], 'lists' => [], 'writes' => [], 'pdf' => []];
		$r['dataset'] = [
			'projects' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bstorm_projects WHERE name LIKE 'TEST-S13P%'"),
			'sources' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bstorm_sources s JOIN {$wpdb->prefix}bstorm_projects p ON p.id = s.project_id WHERE p.name LIKE 'TEST-S13P%'"),
			'source_chunks' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bstorm_source_chunks c JOIN {$wpdb->prefix}bstorm_projects p ON p.id = c.project_id WHERE p.name LIKE 'TEST-S13P%'"),
			'discovery_questions' => count(DiscoveryService::questions((int) $session['id'])),
			'discovery_answers' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}bstorm_discovery_answers WHERE session_id = %d", (int) $session['id'])),
			'knowledge_items' => count(KnowledgeRepository::forProject($pid)),
		];

		foreach ($state['docs'] as $type => $uuid) {
			$d = DocumentService::find($pid, $uuid);
			$r['dataset']["pages_{$type}"] = 1 + array_sum(array_map(fn ($s) => count($s['pages']), $d['content']['sections']));
			$r['dataset']["content_bytes_{$type}"] = strlen(wp_json_encode($d['content']));
		}

		$ux = DocumentService::find($pid, $state['docs']['ux']);
		$r['lists'] = [
			'projects_visible_to_strategist' => $measure(fn () => ProjectRepository::visibleTo($strategist, ['status' => 'all'])),
			'sources_for_project' => $measure(fn () => SourceRepository::forProject($pid)),
			'knowledge_for_project' => $measure(fn () => KnowledgeRepository::forProject($pid)),
			'discovery_sessions' => $measure(fn () => DiscoveryService::forProject($pid)),
			'discovery_questions_100' => $measure(fn () => DiscoveryService::questions((int) $session['id'])),
			'synthesis_runs' => $measure(fn () => SynthesisService::forProject($pid)),
			'documents_ux' => $measure(fn () => DocumentService::forProject($pid, 'ux')),
			'document_revisions' => $measure(fn () => DocumentService::revisions($pid, (int) $ux['id'])),
			'editor_bootstrap_30_pages' => $measure(fn () => EditorService::bootstrap($strategist, $main, DocumentService::find($pid, $ux['uuid']), true)),
			'stale_marks_30_pages' => $measure(fn () => DocumentService::staleMarks($pid, DocumentService::find($pid, $ux['uuid']))),
			'exports_for_document' => $measure(fn () => ExportService::forDocument($pid, (int) $ux['id'])),
		];
		// Zapis edytora (autosave) dokumentu 30 plansz: 5 kolejnych zapisów z drobną zmianą
		$saveTimes = [];
		$saveQueries = 0;

		for ($i = 0; $i < 5; $i++) {
			$d = DocumentService::find($pid, $ux['uuid']);
			$c = $d['content'];
			$c['sections'][0]['pages'][0]['title'] = 'Pomiar zapisu ' . $i;
			$q0 = $wpdb->num_queries;
			$t0 = microtime(true);
			EditorService::save($strategist, $main, $d, $c, (int) $d['lock_version']);
			$saveTimes[] = $ms($t0);
			$saveQueries = max($saveQueries, $wpdb->num_queries - $q0);
		}

		sort($saveTimes);
		$r['writes']['editor_save_30_pages'] = ['ms_median' => $saveTimes[2], 'ms_max' => max($saveTimes), 'queries' => $saveQueries];
		$r['writes'] += array_intersect_key($state['setup'], array_flip(['answer_save_ms_median', 'answer_save_ms_p95', 'answer_save_queries', 'synthesis_100_answers_ms', 'synthesis_100_answers_queries', 'generate_all_ux_fixture_ms', 'generate_all_marketing_fixture_ms', 'parse_job_txt_ms_median', 'add_100_questions_ms', 'create_10_projects_ms']));

		// PDF: oba dokumenty 30 plansz; czas od zlecenia do pliku, rozmiar, pamięć PHP
		foreach ($state['docs'] as $type => $uuid) {
			$d = DocumentService::find($pid, $uuid);
			$t0 = microtime(true);
			$e = ExportService::request($strategist, $main, $d, (int) $d['revision_no'], wp_generate_uuid4());
			$tReq = $ms($t0);
			memory_reset_peak_usage();
			$t1 = microtime(true);
			$work($pid, [ExportService::JOB_TYPE]);
			$x = ExportService::find($pid, $e['uuid']);
			$r['pdf'][$type] = ['status' => $x['status'], 'error' => $x['error_code'], 'pages' => (int) $x['pages'], 'bytes' => (int) $x['bytes'], 'request_ms' => $tReq, 'job_ms' => $ms($t1),
				'php_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'snapshot_bytes' => (int) $wpdb->get_var($wpdb->prepare("SELECT LENGTH(snapshot) FROM {$wpdb->prefix}bstorm_exports WHERE id = %d", (int) $x['id']))];
		}

		file_put_contents($extra, wp_json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
		WP_CLI::line(wp_json_encode($r, JSON_UNESCAPED_UNICODE));
		break;

	case 'cleanup':
		WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S13P', ['launch' => false, 'return' => true]);
		WP_CLI::line('ok');
		break;

	default:
		WP_CLI::error('Nieznana komenda.');
}
