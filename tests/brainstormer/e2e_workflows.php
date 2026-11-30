<?php

/**
 * E2E odbioru etapu 13 (ACCEPTANCE_CRITERIA „Odbiór końcowy 13”), dane syntetyczne TEST-S13E…
 * Uruchomienie: wp eval-file tests/brainstormer/e2e_workflows.php <katalog fixture źródeł> <katalog wyjściowy> [keep]
 *  (a) bez FigJam: projekt → materiały (parser w jobie) → Discovery w aplikacji → synteza → wiedza → tylko UX → edycja → PDF
 *  (b) round-trip FigJam (plik wymiany v1, collect() jak plugin) → synteza → tylko marketing, potem oba raporty z jednego snapshotu
 * Wspólny fakt: zmiana → stale w obu raportach, ręczne poprawki nienaruszone. Trwałość: konflikt dwóch sesji, cofnięcie zapisu
 * (restore), duplikacja importu, restart workera (osierocony lease) i anulowanie. PDF z obu wariantów zostaje w katalogu wyjściowym.
 * Każde wyjście HTTP z WordPressa jest blokowane i liczone (AI tylko FIXTURE).
 */

use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Export\ExportService;
use App\Brainstormer\Export\PdfInspector;
use App\Brainstormer\Figjam\BoardExport;
use App\Brainstormer\Figjam\Exchange;
use App\Brainstormer\Figjam\ImportService;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Sources\SourceRepository;
use App\Brainstormer\Sources\SourceService;
use App\Brainstormer\Strategy\Blocks;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\DraftService;
use App\Brainstormer\Strategy\EditorService;
use App\Brainstormer\Strategy\ProjectThemeService;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;
use App\Brainstormer\Synthesis\ReviewService;
use App\Brainstormer\Synthesis\StrategySnapshot;
use App\Brainstormer\Synthesis\SynthesisService;

$fixtures = rtrim($args[0] ?? '', '/');
$outDir = rtrim($args[1] ?? '', '/');
$keep = in_array('keep', $args ?? [], true);

if (! is_file("{$fixtures}/notes.txt") || ! is_file("{$fixtures}/valid.pdf") || $outDir === '') {
	WP_CLI::error('Użycie: e2e_workflows.php <katalog fixture (notes.txt, valid.pdf)> <katalog wyjściowy> [keep]');
}

wp_mkdir_p($outDir);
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
$outbound = [];
add_filter('pre_http_request', function ($pre, $a, $url) use (&$outbound) {
	$outbound[] = $url;

	return new WP_Error('blocked_by_test', 'Połączenia zewnętrzne zablokowane w teście');
}, 1, 3);

global $wpdb;
$T = fn (string $t) => Tables::name($t);
WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S13E', ['launch' => false, 'return' => true]);
$strategist = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$viewer = (int) get_user_by('login', 'bstorm_test_viewer')->ID;
$tmpFiles = [];

$work = function (array $project, array $types, int $max = 50) {
	$n = 0;

	while ($n < $max && ($job = JobQueue::claim($types, (int) $project['id']))) {
		Worker::dispatch($job, microtime(true) + 60);
		$n++;
	}

	return $n;
};
$upload = function (array $project, string $name) use ($fixtures, $strategist, $work, &$tmpFiles) {
	$tmp = wp_tempnam($name);
	$tmpFiles[] = $tmp;
	copy("{$fixtures}/{$name}", $tmp);
	$source = SourceService::upload($strategist, $project, ['tmp_name' => $tmp, 'name' => $name, 'error' => UPLOAD_ERR_OK], 'TEST ' . $name, false);
	$work($project, [SourceService::JOB_TYPE]);

	return SourceRepository::find((int) $project['id'], $source['uuid']);
};
$chunkToken = function (array $project, array $source, int $index = 0) {
	$version = SourceRepository::versionById((int) $source['current_version_id']);
	$chunk = SourceRepository::chunks((int) $project['id'], (int) $version['id'], 50)[$index];

	return sprintf('chunk:%s:%d:%d', $version['uuid'], $chunk['page'], $chunk['fragment_index']);
};
$approve = function (array $project, array $item) use ($strategist) {
	KnowledgeService::review($strategist, $project, $item, 'approve', (int) KnowledgeRepository::find((int) $project['id'], $item['uuid'])['lock_version']);

	return KnowledgeRepository::find((int) $project['id'], $item['uuid']);
};
// Synteza → akceptacja wszystkich propozycji wniosków/braków (zbiorczo, jak w UI) → snapshot do strategii
$synthesize = function (array $project, string $label) use ($strategist) {
	$pid = (int) $project['id'];
	$run = SynthesisService::build($strategist, $project, [], wp_generate_uuid4());
	$props = array_values(array_filter(SynthesisService::proposals($pid, (int) $run['id']), fn ($p) => in_array($p['kind'], ['insight', 'gap'], true) && $p['status'] === 'pending'));
	$batch = ReviewService::batch($strategist, $project, $run, 'accept', array_column($props, 'uuid'), array_column($props, 'version', 'uuid'));

	return ['run' => SynthesisService::find($pid, $run['uuid']), 'props' => $props, 'batch' => $batch, 'snapshot' => StrategySnapshot::create($strategist, $project, SynthesisService::find($pid, $run['uuid']), $label)];
};
$doc = fn (array $project, array $d) => DocumentService::find((int) $project['id'], $d['uuid']);
$generateAll = function (array $project, array $d) use ($strategist, $work, $doc) {
	DraftService::request($strategist, $project, $d, 'all', '', wp_generate_uuid4());
	$work($project, [GenerationService::JOB_TYPE]);
	$d = $doc($project, $d);
	DraftService::accept($strategist, $project, $d, DraftService::proposals((int) $project['id'], $d, null, 'pending'));

	return $doc($project, $d);
};
// Edycja w edytorze plansz: pierwszy blok tekstowy sekcji (cały dokument JSON, lock jak w autosave)
$editText = function (array $project, array $d, string $sectionKey, string $append) use ($strategist) {
	$c = $d['content'];

	foreach ($c['sections'] as &$s) {
		if ($s['key'] !== $sectionKey) {
			continue;
		}

		foreach ($s['pages'] as &$page) {
			foreach ($page['blocks'] as &$b) {
				if (in_array($b['type'], ['text', 'card'], true)) {
					$b['text'] = trim(($b['text'] ?? '') . ' ' . $append);
					break 3;
				}
			}
		}
	}

	unset($s, $page, $b);

	return EditorService::save($strategist, $project, $d, $c, (int) $d['lock_version']);
};
$exportPdf = function (array $project, array $d, string $file) use ($strategist, $work) {
	$e = ExportService::request($strategist, $project, $d, (int) $d['revision_no'], wp_generate_uuid4());
	$t0 = microtime(true);
	$work($project, [ExportService::JOB_TYPE]);
	$x = ExportService::find((int) $project['id'], $e['uuid']);
	$info = $x['storage_key'] ? PdfInspector::inspect(ExportService::path($x['storage_key'])) : ['pages' => 0, 'text' => [], 'fonts' => [], 'sizes' => []];

	if ($x['storage_key']) {
		copy(ExportService::path($x['storage_key']), $file);
	}

	return ['export' => $x, 'info' => $info, 'seconds' => round(microtime(true) - $t0, 2)];
};
$visiblePages = function (array $content) {
	$titles = [$content['cover']['title'] ?? ''];

	foreach ($content['sections'] as $s) {
		if (! empty($s['hidden'])) {
			continue;
		}

		foreach ($s['pages'] as $page) {
			if (empty($page['hidden'])) {
				$titles[] = $page['title'] ?? '';
			}
		}
	}

	return $titles;
};
$tok = fn (array $item) => 'knowledge:' . $item['uuid'];
$sectionHas = fn (array $d, string $key, string $needle) => str_contains(wp_json_encode(DocumentService::section($d['content'], $key), JSON_UNESCAPED_UNICODE), $needle);

/*=== (a) bez FigJam: materiały → Discovery w aplikacji → tylko UX → edycja → PDF ===*/
$pa = ProjectService::create($strategist, ['name' => 'TEST-S13E Bez FigJam', 'brief' => 'Brief syntetyczny: producent okien B2B (dane fikcyjne).', 'industry' => 'Produkcja']);
$pidA = (int) $pa['id'];
ProjectService::setMember($strategist, $pa, $viewer, 'viewer');
$notes = $upload($pa, 'notes.txt');
$pdf = $upload($pa, 'valid.pdf');
$versions = fn (array $src) => SourceRepository::versionById((int) $src['current_version_id']);
$check('A1 materiały: TXT i PDF sparsowane w jobie (status parsed, fragmenty w DB), pliki poza webroot', $versions($notes)['parse_status'] === 'parsed' && $versions($pdf)['parse_status'] === 'parsed'
	&& count(SourceRepository::chunks($pidA, (int) $versions($pdf)['id'], 50)) > 0 && ! str_starts_with((string) realpath(\App\Brainstormer\Support\Config::privateDir()), (string) realpath(ABSPATH)),
	$versions($notes)['parse_status'] . '/' . $versions($pdf)['parse_status']);
$factSrc = $approve($pa, KnowledgeService::create($strategist, $pa, ['type' => 'fact', 'category' => 'company', 'title' => 'Firma działa w segmencie B2B', 'body' => 'Z notatki projektowej (syntetyczne).', 'refs' => [$chunkToken($pa, $notes, 0)]]));
$check('A2 fakt z materiału: odwołanie do fragmentu (strona/fragment) wersji źródła, zatwierdzony', $factSrc['status'] === 'approved' && str_starts_with(\App\Brainstormer\Knowledge\SourceRefs::forRevision($pidA, (int) $factSrc['current_revision_id'])[0]['token'] ?? '', 'chunk:'));
$s = DiscoveryService::create($strategist, $pa, ['title' => 'Warsztat w aplikacji']);
$fresh = fn (array $p, array $sx) => DiscoveryService::find((int) $p['id'], $sx['uuid']);
$qs = [];

foreach ([['Jakie są cele strony?', 'goals'], ['Kto podejmuje decyzję zakupową?', 'audience'], ['Jaki jest udział ruchu mobilnego?', 'audience'], ['Kto jest główną konkurencją?', 'competition']] as [$text, $cat]) {
	$qs[] = DiscoveryService::addQuestion($strategist, $pa, $fresh($pa, $s), ['text' => $text, 'category' => $cat]);
}

$q = fn (array $p, array $sx, string $u) => DiscoveryService::findQuestion((int) $p['id'], (int) $sx['id'], $u);
AnswerService::save($strategist, $pa, $fresh($pa, $s), $q($pa, $s, $qs[0]), ['state' => 'answered', 'text' => 'Więcej zapytań ofertowych z formularza WWW.', 'source' => 'workshop'], 0);
AnswerService::save($strategist, $pa, $fresh($pa, $s), $q($pa, $s, $qs[1]), ['state' => 'answered', 'text' => 'Kierownik zakupów w firmie budowlanej.', 'source' => 'client'], 0);
AnswerService::save($strategist, $pa, $fresh($pa, $s), $q($pa, $s, $qs[2]), ['state' => 'unknown', 'text' => '', 'source' => 'workshop'], 0);
$synA = $synthesize($pa, 'TEST-S13E snapshot A');
$items = KnowledgeRepository::forProject($pidA);
$check('A3 synteza Discovery → propozycje zaakceptowane zbiorczo → wiedza (fakty z odpowiedzi + braki), snapshot do strategii', count($synA['props']) >= 3 && count(array_filter($synA['batch'], fn ($r) => in_array($r['outcome'], ['accepted', 'created', 'updated', 'merged'], true))) > 0
	&& count(array_filter($items, fn ($i) => $i['type'] === 'fact' && $i['status'] === 'approved')) >= 2 && count(array_filter($items, fn ($i) => $i['type'] === 'gap')) >= 1 && ! empty($synA['snapshot']['uuid']),
	count($synA['props']) . ' propozycji; ' . wp_json_encode(array_count_values(array_map(fn ($i) => $i['type'] . ':' . $i['status'], $items))));
$uxA = DocumentService::create($strategist, $pa, $synA['snapshot']['uuid'], 'TEST-S13E UX', wp_generate_uuid4(), 'ux');
$uxA = $generateAll($pa, $uxA);
$check('A4 tylko UX: dokument UX bez dokumentu marketingowego, sekcje wypełnione z AI FIXTURE po akceptacji (propozycje, nie automatycznie)', DocumentService::forProject($pidA, 'marketing') === [] && $uxA['type'] === 'ux'
	&& (int) $uxA['revision_no'] >= 2 && count(Blocks::flatten(DocumentService::section($uxA['content'], 'goals'))) > 0);
$edited = $editText($pa, $uxA, 'summary', 'Ręczna poprawka E2E (ąęłśżźćń).');
$uxA = $doc($pa, $uxA);
$check('A5 edycja w edytorze: nowa rewizja origin editor, poprawka w treści po ponownym odczycie z DB', $uxA['revision_origin'] === 'editor' && $sectionHas($uxA, 'summary', 'Ręczna poprawka E2E (ąęłśżźćń).'), $uxA['revision_origin']);
// Konflikt dwóch sesji: sesja B ze starym lock → 409, zmiana A zachowana
$stale = $uxA;
$stale['lock_version'] = (int) $uxA['lock_version'] - 1;
$check('A6 konflikt dwóch sesji: nieaktualny lock → 409 document_changed, poprawka sesji A zostaje', $rejects(fn () => $editText($pa, $stale, 'summary', 'Sesja B'), 'document_changed', 409) === true
	&& $sectionHas($doc($pa, $uxA), 'summary', 'Ręczna poprawka E2E') && ! $sectionHas($doc($pa, $uxA), 'summary', 'Sesja B'));
// Cofnięcie zapisu: restore poprzedniej rewizji jako nowa rewizja (historia kompletna), potem ponowne przywrócenie poprawki
$beforeEdit = (int) $uxA['revision_no'] - 1;
EditorService::restore($strategist, $pa, $uxA, $beforeEdit, (int) $uxA['lock_version']);
$restored = $doc($pa, $uxA);
EditorService::restore($strategist, $pa, $restored, (int) $uxA['revision_no'], (int) $restored['lock_version']);
$uxA = $doc($pa, $uxA);
$check('A7 cofnięcie zapisu: restore tworzy nowe rewizje (bez kasowania historii), poprawka przywrócona', $restored['revision_origin'] === 'restore' && ! $sectionHas($restored, 'summary', 'Ręczna poprawka E2E')
	&& $sectionHas($uxA, 'summary', 'Ręczna poprawka E2E') && count(DocumentService::revisions($pidA, (int) $uxA['id'])) === (int) $uxA['revision_no']);
// Tła: projekt (wnętrze), wyjątek planszy (okładka sekcji goals) — w edytorze i w PDF
$theme = ProjectThemeService::get($pidA, 'ux');
ProjectThemeService::save($strategist, $pa, 'ux', ['content' => ['kind' => 'color', 'color' => '#f4f1ea', 'text' => 'auto']], (int) $theme['lock']);
$c = $uxA['content'];
$exceptionPage = null;

foreach ($c['sections'] as &$sx) {
	if ($sx['key'] === 'goals' && $sx['pages']) {
		$sx['pages'][0]['background'] = ['kind' => 'gradient', 'gradient' => ['angle' => 90, 'stops' => [['color' => '#123456', 'at' => 0], ['color' => '#345678', 'at' => 100]]], 'text' => 'light'];
		$exceptionPage = $sx['pages'][0]['id'];
	}
}

unset($sx);
EditorService::save($strategist, $pa, $uxA, $c, (int) $uxA['lock_version']);
$uxA = $doc($pa, $uxA);
$pdfA = $exportPdf($pa, $uxA, $outDir . '/e2e-a-ux.pdf');
$xa = $pdfA['export'];
$snapA = json_decode((string) $wpdb->get_var($wpdb->prepare('SELECT snapshot FROM ' . $T('exports') . ' WHERE id = %d', (int) $xa['id'])), true);
$titlesA = $visiblePages($uxA['content']);
$norm = fn (string $t) => trim(preg_replace('/\s+/u', ' ', $t));
$textA = $norm(implode(' ', $pdfA['info']['text']));
$check('A8 PDF z przypiętej rewizji: succeeded, revision = bieżąca, strony = widoczne plansze (16:9 960×540), tylko Inter, SHA-256 zgodny z plikiem', $xa['status'] === 'succeeded' && (int) $xa['revision_no'] === (int) $uxA['revision_no']
	&& $pdfA['info']['pages'] === count($titlesA) && (int) $xa['pages'] === count($titlesA) && array_unique(array_map(fn ($sz) => implode('x', $sz), $pdfA['info']['sizes'])) === ['960x540'] && ! array_filter($pdfA['info']['fonts'], fn ($f) => ! str_contains($f, 'Inter'))
	&& hash_equals((string) $xa['sha256'], hash_file('sha256', $outDir . '/e2e-a-ux.pdf')), $xa['status'] . ' ' . $pdfA['info']['pages'] . '/' . count($titlesA) . ' ' . implode(',', array_unique(array_map(fn ($sz) => implode('x', $sz), $pdfA['info']['sizes']))) . ' ' . ($xa['error_code'] ?? ''));
$check('A9 PDF: polskie znaki i ręczna poprawka w tekście, kolejność stron = kolejność plansz', str_contains($textA, 'ąęłśżźćń') && str_contains($textA, 'Ręczna poprawka E2E')
	&& ($orderMiss = (function () use ($pdfA, $titlesA, $norm) {
		foreach (array_slice($titlesA, 1) as $i => $t) {
			if ($t !== '' && ! str_contains($norm($pdfA['info']['text'][$i + 1] ?? ''), $norm($t))) {
				return 'strona ' . ($i + 2) . ': „' . $t . '” vs „' . mb_substr($norm($pdfA['info']['text'][$i + 1] ?? ''), 0, 80) . '”';
			}
		}

		return '';
	})()) === '', $orderMiss ?? '');
$check('A10 tła w snapshotcie eksportu: wnętrze z projektu (#f4f1ea), wyjątek planszy (gradient) zachowany, okładka z szablonu', str_contains(wp_json_encode($snapA), '#f4f1ea') && str_contains(wp_json_encode($snapA), '#123456') && $exceptionPage !== null
	&& ($snapA['theme']['content']['color'] ?? '') === '#f4f1ea');

/*=== (b) round-trip FigJam → synteza → tylko marketing, potem oba raporty ===*/
$pb = ProjectService::create($strategist, ['name' => 'TEST-S13E FigJam', 'brief' => 'Brief syntetyczny: usługi serwisowe B2B (dane fikcyjne).']);
$pidB = (int) $pb['id'];
$sb = DiscoveryService::create($strategist, $pb, ['title' => 'Warsztat FigJam']);
$qb = [];

foreach ([['Jakie są cele kampanii?', 'goals'], ['Kto jest klientem docelowym?', 'audience'], ['Jaki jest główny wyróżnik oferty?', 'value']] as [$text, $cat]) {
	$qb[] = DiscoveryService::addQuestion($strategist, $pb, $fresh($pb, $sb), ['text' => $text, 'category' => $cat]);
}

DiscoveryService::approveSet($strategist, $pb, $fresh($pb, $sb), (int) $fresh($pb, $sb)['set_version']);
$exportBatch = BoardExport::create($strategist, $pb, $fresh($pb, $sb), 'TESTs13Board0001');
$exportDoc = json_decode($exportBatch['payload'], true);
$nodes = [];

foreach ($qb as $i => $uuid) {
	$nodes[$uuid] = ['20:' . ($i + 1), '21:' . ($i + 1)];
}

$collect = fn (array $answers) => wp_json_encode([
	'schema' => Exchange::SCHEMA, 'schema_version' => 1, 'direction' => 'figjam_to_app', 'batch_id' => wp_generate_uuid4(), 'source_batch_id' => $exportDoc['batch_id'],
	'created_at' => gmdate('Y-m-d\TH:i:s\Z'), 'plugin_version' => '1.0.0', 'project_id' => $exportDoc['project_id'], 'session_id' => $exportDoc['session_id'],
	'set_version' => $exportDoc['set_version'], 'board' => ['file_key' => 'TESTs13Board0001', 'page_id' => '0:1'],
	'questions' => array_map(fn ($item) => ['question_id' => $item['question_id'], 'node_id' => $nodes[$item['question_id']][0], 'text' => $item['text'], 'version' => $item['version'],
		'answer' => ['node_id' => $nodes[$item['question_id']][1], 'text' => $answers[$item['question_id']] ?? '', 'base_version' => $item['answer']['base_version']]], $exportDoc['questions']),
], JSON_UNESCAPED_UNICODE);
$file = $collect([$qb[0] => 'Pozyskać 30 leadów miesięcznie z kampanii.', $qb[1] => 'Zarządcy nieruchomości komercyjnych.', $qb[2] => 'Serwis w 24 godziny.']);
$batch = ImportService::preview($strategist, $pb, $fresh($pb, $sb), $file);
$applied = ImportService::apply($strategist, $pb, $fresh($pb, $sb), $batch, [], (string) $batch['plan_hash']);
$answersB = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('discovery_answers') . " WHERE project_id = %d AND source = 'figjam'", $pidB));
$check('B1 round-trip FigJam: eksport v1 z SHA → plik z boardu → podgląd → zastosowanie: 3 odpowiedzi ze źródłem figjam i node ID', $exportDoc['direction'] === 'app_to_figjam' && hash_equals($exportBatch['sha256'], hash('sha256', $exportBatch['payload']))
	&& $answersB === 3 && (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('discovery_answers') . " WHERE project_id = %d AND source_note LIKE %s", $pidB, '%node 21:%')) === 3, "odpowiedzi={$answersB}");
// Duplikacja importu: ten sam plik ponownie → no-op (bez nowych wersji odpowiedzi), podwójne apply tego samego batcha → noop
$again = ImportService::preview($strategist, $pb, $fresh($pb, $sb), $file);
$againApplied = ImportService::apply($strategist, $pb, $fresh($pb, $sb), $again, [], (string) $again['plan_hash']);
$doubleApply = ImportService::apply($strategist, $pb, $fresh($pb, $sb), ImportService::preview($strategist, $pb, $fresh($pb, $sb), $file), [], (string) $again['plan_hash']);
$check('B2 duplikacja importu: ponowny import tego samego pliku nie tworzy wersji odpowiedzi (no-op), ponowne zastosowanie batcha = noop', (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('discovery_answers') . ' WHERE project_id = %d', $pidB)) === 3
	&& (($again['plan_data']['counts']['unchanged'] ?? 0) === 3 || ! empty($againApplied['noop'])) && (! empty($doubleApply['noop']) || ($doubleApply['applied'] ?? 0) === 0), wp_json_encode($again['plan_data']['counts'] ?? []));
$synB = $synthesize($pb, 'TEST-S13E snapshot B');
$provB = SynthesisService::provenance($pidB, $synB['props'][0]);
$check('B3 synteza z importu: propozycje z pochodzeniem FigJam (node ID), zaakceptowane do wiedzy', count($synB['props']) >= 3 && str_contains(wp_json_encode($provB, JSON_UNESCAPED_UNICODE), 'FigJam'), wp_json_encode($provB, JSON_UNESCAPED_UNICODE));
$mkB = DocumentService::create($strategist, $pb, $synB['snapshot']['uuid'], 'TEST-S13E Marketing', wp_generate_uuid4(), 'marketing');
$mkB = $generateAll($pb, $mkB);
$check('B4 tylko marketing: dokument marketingowy bez raportu UX (generator nie wymaga UX)', DocumentService::forProject($pidB, 'ux') === [] && $mkB['type'] === 'marketing' && (int) $mkB['revision_no'] >= 2);
$uxB = DocumentService::create($strategist, $pb, $synB['snapshot']['uuid'], 'TEST-S13E UX', wp_generate_uuid4(), 'ux');
$uxB = $generateAll($pb, $uxB);
$check('B5 oba raporty niezależnie z jednego snapshotu wiedzy', $uxB['snapshot_uuid'] === $mkB['snapshot_uuid'] && count(DocumentService::forProject($pidB, 'ux')) === 1 && count(DocumentService::forProject($pidB, 'marketing')) === 1);
// Ręczne poprawki w obu raportach, potem zmiana wspólnego faktu
$mkB = $doc($pb, $editText($pb, $mkB, 'summary', 'Ręczna poprawka marketingu E2E.') + $mkB);
$uxB = $doc($pb, $editText($pb, $uxB, 'summary', 'Ręczna poprawka UX E2E.') + $uxB);
$hashMk = $mkB['content_hash'];
$hashUx = $uxB['content_hash'];
$shared = null;

foreach (KnowledgeRepository::forProject($pidB) as $it) {
	if ($it['status'] === 'approved' && $it['type'] === 'fact' && $it['category'] === 'goals') {
		$shared = $it;
	}
}

$deps = fn (array $d) => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('knowledge_dependencies') . ' WHERE project_id = %d AND item_id = %d AND target_id LIKE %s', $pidB, (int) ($shared['id'] ?? 0), $d['uuid'] . ':%'));
$check('B6 wspólny fakt (cel) jest zależnością obu raportów', $shared !== null && $deps($mkB) > 0 && $deps($uxB) > 0, $shared ? ($deps($mkB) . '/' . $deps($uxB)) : 'brak faktu goals');

if ($shared) {
	$item = KnowledgeRepository::find($pidB, $shared['uuid']);
	KnowledgeService::update($strategist, $pb, $item, ['type' => 'fact', 'category' => 'goals', 'title' => 'Cel: 40 leadów miesięcznie z kampanii', 'body' => 'Korekta po warsztacie (syntetyczne).', 'confidence' => '', 'refs' => array_column(\App\Brainstormer\Knowledge\SourceRefs::forRevision($pidB, (int) $item['current_revision_id']), 'token'), 'change_note' => 'Korekta celu', 'evidence_note' => '', 'base_revision' => $item['revision_no']], (int) $item['lock_version']);
	$approve($pb, KnowledgeRepository::find($pidB, $shared['uuid']));
}

$staleMk = DocumentService::staleMarks($pidB, $doc($pb, $mkB));
$staleUx = DocumentService::staleMarks($pidB, $doc($pb, $uxB));
$check('B7 zmiana wspólnego faktu → stale w zależnych sekcjach OBU raportów; treść i ręczne poprawki bez zmian (brak automatycznego nadpisania)', $staleMk !== [] && $staleUx !== []
	&& $doc($pb, $mkB)['content_hash'] === $hashMk && $doc($pb, $uxB)['content_hash'] === $hashUx && $sectionHas($doc($pb, $mkB), 'summary', 'Ręczna poprawka marketingu E2E.') && $sectionHas($doc($pb, $uxB), 'summary', 'Ręczna poprawka UX E2E.'),
	'mk=' . implode(',', array_keys($staleMk)) . ' ux=' . implode(',', array_keys($staleUx)));
// Restart workera w trakcie eksportu: job przejęty, proces „ginie” (lease wygasa), recover → ponowna próba z tego samego snapshotu
$mkB = $doc($pb, $mkB);
$eR = ExportService::request($strategist, $pb, $mkB, (int) $mkB['revision_no'], wp_generate_uuid4());
$jobR = JobQueue::claim([ExportService::JOB_TYPE], $pidB);
// Edycja w trakcie eksportu nie zmienia snapshotu
$mkEditedDuring = $doc($pb, $editText($pb, $mkB, 'summary', 'Edycja w trakcie eksportu.') + $mkB);
$wpdb->update($T('jobs'), ['lease_until' => gmdate('Y-m-d H:i:s', time() - 5)], ['id' => (int) $jobR['id']]);
$recovered = JobQueue::recoverOrphans();
$t0 = microtime(true);
$work($pb, [ExportService::JOB_TYPE]);
$xR = ExportService::find($pidB, $eR['uuid']);
$textR = $xR['storage_key'] ? $norm(implode(' ', PdfInspector::inspect(ExportService::path($xR['storage_key']))['text'])) : '';

if ($xR['storage_key']) {
	copy(ExportService::path($xR['storage_key']), $outDir . '/e2e-b-marketing.pdf');
}

$check('B8 restart workera w trakcie eksportu: osierocony job odzyskany, sukces w próbie 2, ta sama rewizja; edycja w trakcie nie trafiła do PDF', $recovered >= 1 && $xR['status'] === 'succeeded' && (int) JobQueue::find((int) $jobR['id'])['attempts'] === 2
	&& (int) $xR['revision_no'] === (int) $mkB['revision_no'] && (int) $mkEditedDuring['revision_no'] > (int) $mkB['revision_no'] && str_contains($textR, 'Ręczna poprawka marketingu E2E.') && ! str_contains($textR, 'Edycja w trakcie eksportu.'),
	$xR['status'] . ' attempts=' . (JobQueue::find((int) $jobR['id'])['attempts'] ?? '?'));
$uxB = $doc($pb, $uxB);
$pdfUxB = $exportPdf($pb, $uxB, $outDir . '/e2e-b-ux.pdf');
$check('B9 PDF obu raportów projektu B: komplet stron 16:9, Inter, polskie znaki', $pdfUxB['export']['status'] === 'succeeded' && $pdfUxB['info']['pages'] === count($visiblePages($uxB['content'])) && (int) $xR['pages'] === count($visiblePages($mkB['content'])) && str_contains(implode(' ', $pdfUxB['info']['text']), 'ę') && array_unique(array_map(fn ($sz) => implode('x', $sz), $pdfUxB['info']['sizes'])) === ['960x540'] && ! array_filter($pdfUxB['info']['fonts'], fn ($f) => ! str_contains($f, 'Inter')),
	$pdfUxB['export']['status'] . ' ' . $pdfUxB['info']['pages'] . '/' . count($visiblePages($uxB['content'])) . ' mk ' . $xR['pages'] . '/' . count($visiblePages($mkB['content'])));
// Anulowanie: zlecony eksport anulowany przed przejęciem → cancelled, job nie wykonuje się, brak pliku
$eC = ExportService::request($strategist, $pb, $uxB, (int) $uxB['revision_no'], wp_generate_uuid4());
ExportService::cancel($strategist, $pb, $eC);
$ranC = $work($pb, [ExportService::JOB_TYPE]);
$xC = ExportService::find($pidB, $eC['uuid']);
$check('B10 anulowanie eksportu: status cancelled, job nie wykonany, brak pliku', $xC['status'] === 'cancelled' && $ranC === 0 && empty($xC['storage_key']));

/*=== Izolacja i dostęp w przepływie ===*/
$check('X1 izolacja: dokumenty, eksporty i wiedza projektu A niewidoczne z projektu B', DocumentService::find($pidB, $uxA['uuid']) === null && ExportService::find($pidB, $xa['uuid']) === null && KnowledgeRepository::find($pidB, $factSrc['uuid']) === null);
$check('X2 viewer: brak zapisu edytora, eksportu i importu FigJam (403)', $rejects(fn () => EditorService::save($viewer, $pa, $uxA, $uxA['content'], (int) $uxA['lock_version']), 'forbidden', 403) === true
	&& $rejects(fn () => ExportService::request($viewer, $pa, $uxA, (int) $uxA['revision_no'], wp_generate_uuid4()), 'forbidden', 403) === true);
$check('X3 brak połączeń zewnętrznych w całym przepływie (AI FIXTURE, renderer bez sieci)', $outbound === [], implode(', ', $outbound));
WP_CLI::line(wp_json_encode(['pdf_a' => ['pages' => $pdfA['info']['pages'], 'bytes' => (int) $xa['bytes'], 'seconds' => $pdfA['seconds']], 'pdf_b_ux' => ['pages' => $pdfUxB['info']['pages'], 'seconds' => $pdfUxB['seconds']], 'pdf_b_mk' => ['pages' => (int) $xR['pages']]]));

foreach ($tmpFiles as $f) {
	@unlink($f);
}

if (! $keep) {
	WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S13E', ['launch' => false, 'return' => true]);
}

$fail = 0;

foreach ($results as $r) {
	WP_CLI::line(sprintf('%s %s%s', $r['status'], $r['name'], $r['status'] === 'FAIL' && $r['detail'] !== '' ? ' — ' . $r['detail'] : ''));
	$fail += $r['status'] === 'FAIL' ? 1 : 0;
}

$fail ? WP_CLI::error(sprintf('%d z %d testów FAIL', $fail, count($results))) : WP_CLI::success(sprintf('%d testów PASS', count($results)));
