<?php

/**
 * Testy integracyjne etapu 10: Generator Marketing Strategy.
 * Uruchomienie: wp eval-file tests/brainstormer/marketing_integration.php [keep]
 * Fixture (syntetyczne, TEST-S10…):
 *  - projekt M: tylko marketing, częściowa wiedza bez baseline (hipoteza, fakt o firmie, brak);
 *  - projekt S: wspólna wiedza dla UX i marketingu z jednego snapshotu (fakt o celu jako baseline);
 *  - projekt B: izolacja.
 * Sprawdza budżet (jednostki, waluta, okres, założenia), KPI cel vs wartość rzeczywista, brak połączeń zewnętrznych,
 * regenerację sekcji i aktualizację wiedzy bez nadpisania ręcznych poprawek. Usuwane na końcu.
 */

use App\Brainstormer\Ai\AiConfig;
use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Ai\ProposalService;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Projects\NoteService;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Strategy\Blocks;
use App\Brainstormer\Strategy\DocumentSchema;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\DraftService;
use App\Brainstormer\Strategy\Template;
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
		return $e->errorCode === $code && ($status === null || $e->status === $status) ? true : $e->errorCode . ' (' . $e->status . ')';
	}
};

// Każde wyjście HTTP z WordPressa w czasie testu (AI, systemy reklamowe, cokolwiek) jest liczone i blokowane.
$outbound = [];
add_filter('pre_http_request', function ($pre, $args, $url) use (&$outbound) {
	$outbound[] = $url;

	return new WP_Error('blocked_by_test', 'Połączenia zewnętrzne zablokowane w teście');
}, 1, 3);

global $wpdb;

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
$generate = function (array $project, array $d, string $section, string $scenario = 'valid', ?string $snapshot = null) use ($strategist, $work) {
	$run = DraftService::request($strategist, $project, $d, $section, $snapshot ?? '', wp_generate_uuid4(), ['fixture_scenario' => $scenario]);
	$work($project);

	return GenerationService::find((int) $project['id'], $run['uuid']);
};
$props = fn (array $project, array $d, array $run) => DraftService::proposals((int) $project['id'], $d, (int) $run['id']);
$section = fn (array $d, string $key) => DocumentService::section($d['content'], $key);
$blocksOf = fn (array $d, string $key) => Blocks::flatten(DocumentService::section($d['content'], $key));
$num = fn ($v) => Blocks::number($v);
// Formularz poprawki sekcji z bieżącej treści (jak w widoku edit.blade.php)
$form = function (array $s, ?callable $mutate = null) use ($num) {
	$blocks = [];

	foreach (Blocks::flatten($s) as $b) {
		$f = ['id' => $b['id'], 'title' => $b['title'] ?? ''];
		$f += match ($b['type']) {
			'text', 'card' => ['text' => $b['text']],
			'list' => ['items' => implode("\n", $b['items'])],
			'table' => ['columns' => implode(' | ', $b['columns']), 'rows' => implode("\n", array_map(fn ($r) => implode(' | ', $r), $b['rows']))],
			'swot' => array_map(fn ($l) => implode("\n", $l), $b['quadrants']),
			'kpi' => ['kpis' => implode("\n", array_map(fn ($r) => implode(' | ', [$r['metric'], $r['unit'], Blocks::PERIODS[$r['period']], $num($r['baseline']), $num($r['target']), $r['assumption'], $num($r['actual'] ?? null), $r['actual_source'] ?? '']), $b['kpis']))],
			'budget' => ['currency' => $b['currency'], 'period' => $b['period'], 'scenarios' => implode("\n", array_map(fn ($sc) => implode(' | ', [$sc['name'], Blocks::money($sc['amount']), implode('; ', $sc['assumptions']), implode('; ', array_map(fn ($it) => $it['label'] . ' = ' . Blocks::money($it['amount']), $sc['items'] ?? []))]), $b['scenarios']))],
			'funnel' => ['funnel' => array_map(fn ($st) => ['goal' => $st['goal'], 'channels' => implode("\n", $st['channels']), 'content' => implode("\n", $st['content']), 'kpis' => implode("\n", $st['kpis'])], $b['funnel'])],
			'campaign' => ['objective' => $b['objective'], 'audience' => $b['audience'] ?? '', 'timing' => $b['timing'], 'message' => $b['message'] ?? '', 'channels' => implode("\n", $b['channels']), 'assumptions' => implode("\n", $b['assumptions'])],
			'channel' => ['role' => $b['role'], 'cadence' => $b['cadence'] ?? '', 'content' => implode("\n", $b['content'] ?? []), 'assumptions' => implode("\n", $b['assumptions'])],
			default => [],
		};
		$blocks[] = $f;
	}

	$input = ['title' => $s['title'], 'hidden' => $s['hidden'] ? '1' : '', 'gaps' => implode("\n", array_column($s['gaps'], 'text')), 'assumptions' => implode("\n", $s['assumptions']), 'blocks' => $blocks, 'new_title' => '', 'new_text' => ''];

	return $mutate ? $mutate($input) : $input;
};
$tok = fn (array $item) => 'knowledge:' . $item['uuid'];
$tpl = Template::get('marketing');
$keys = Template::keys($tpl);

/*--- Fixture M: tylko marketing, częściowa wiedza, brak baseline ---*/
$pm = ProjectService::create($strategist, ['name' => 'TEST-S10 MKT M', 'brief' => 'Brief syntetyczny: usługi B2B.']);
$pb = ProjectService::create($strategist, ['name' => 'TEST-S10 MKT B']);
ProjectService::setMember($strategist, $pm, $viewer, 'viewer');
$pid = (int) $pm['id'];
NoteService::create($strategist, $pm, ['title' => 'Notatka (syntetyczna)', 'body' => 'Firma działa od 2010 roku.']);
$noteM = $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . $T('project_notes') . ' WHERE project_id = %d ORDER BY id DESC LIMIT 1', $pid));
$hypoM = $approve($pm, KnowledgeService::create($strategist, $pm, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent: dział zakupów', 'body' => 'Hipoteza zespołu (syntetyczna).']));
$factM = $approve($pm, KnowledgeService::create($strategist, $pm, ['type' => 'fact', 'category' => 'company', 'title' => 'Firma działa od 2010 roku', 'body' => 'Fakt z notatki (syntetyczny).', 'refs' => ['note:' . $noteM]]));
$gapM = $approve($pm, KnowledgeService::create($strategist, $pm, ['type' => 'gap', 'category' => 'goals', 'title' => 'Brak danych o liczbie zapytań z WWW', 'body' => 'Do uzupełnienia.']));
$snapM = SnapshotService::create($strategist, $pm, 'TEST-S10 snapshot M');
$approve($pb, KnowledgeService::create($strategist, $pb, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Wiedza projektu B', 'body' => 'Nie może trafić do M.']));
$snapB = SnapshotService::create($strategist, $pb, 'TEST-S10 snapshot B');

/*--- M1: dokument z szablonu bez raportu UX ---*/
$token = wp_generate_uuid4();
$d = DocumentService::create($strategist, $pm, $snapM['uuid'], '', $token, 'marketing');
$goals = $section($d, 'goals');
$gapTexts = array_column($goals['gaps'], 'text');
$check('M1 raport marketingowy bez raportu UX: typ marketing, szablon marketing@1, 12 sekcji w kolejności, schemat zgodny, brak dokumentów UX', $d['type'] === 'marketing' && (int) $d['template_version'] === 1 && $d['content']['template']['id'] === 'marketing'
	&& array_column($d['content']['sections'], 'key') === $keys && count($keys) === 12 && DocumentSchema::validate($d['content']) === []
	&& DocumentService::forProject($pid, 'ux') === [] && count(DocumentService::forProject($pid, 'marketing')) === 1 && str_starts_with($d['title'], 'Marketing Strategy'));
$check('M1b idempotentne utworzenie (ten sam token) → ten sam dokument; token UX nie koliduje z marketingiem', DocumentService::create($strategist, $pm, $snapM['uuid'], '', $token, 'marketing')['uuid'] === $d['uuid']);
$check('M2 brak baseline widoczny: zasada baseline w sekcji celów + brak „Brak baseline” + brak ze snapshotu (wpis gap), bez liczb', in_array('Baseline', array_column($blocksOf($d, 'goals'), 'title'), true)
	&& (bool) array_filter($gapTexts, fn ($t) => str_starts_with($t, 'Brak baseline')) && in_array('Brak danych o liczbie zapytań z WWW', $gapTexts, true)
	&& ! array_filter($blocksOf($d, 'goals'), fn ($b) => $b['type'] === 'kpi'));
$check('M3 typ nieznany → type_invalid; viewer → 403', $rejects(fn () => DocumentService::create($strategist, $pm, $snapM['uuid'], '', wp_generate_uuid4(), 'sales'), 'type_invalid', 400) === true
	&& $rejects(fn () => DocumentService::create($viewer, $pm, $snapM['uuid'], '', wp_generate_uuid4(), 'marketing'), 'forbidden', 403) === true);

/*--- G: generowanie całości (fixture) — propozycje, nic nie nadpisane ---*/
$runAll = $generate($pm, $d, 'all');
$all = $props($pm, $d, $runAll);
$byKey = array_column($all, null, 'target_id');
$p = fn (string $key) => $byKey[$d['uuid'] . ':' . $key] ?? null;
$check('G1 całość → 12 propozycji document_section (kind marketing_strategy), dokument bez zmian (r1)', $runAll['status'] === 'succeeded' && $runAll['kind'] === 'marketing_strategy' && count($all) === 12
	&& (int) $doc($pm, $d)['revision_no'] === 1 && $revCount($d) === 1, $runAll['status'] . ' ' . count($all) . ' ' . ($runAll['error_code'] ?? ''));
$kpiGoals = $p('goals')['payload_data']['blocks'][0] ?? [];
$check('G2 KPI z AI: baseline bez faktu → null (brak danych, nie 0) + flaga baseline_unverified; „wynik” od AI usunięty (actual_removed)', $kpiGoals['type'] === 'kpi'
	&& array_column($kpiGoals['kpis'], 'baseline') === [null, null] && array_column($kpiGoals['kpis'], 'actual') === [null, null]
	&& in_array('baseline_unverified', $p('goals')['flag_list'], true) && in_array('actual_removed', $p('goals')['flag_list'], true)
	&& ! str_contains(Blocks::blockText($kpiGoals), ': 0 ') && str_contains(Blocks::blockText($kpiGoals), 'baseline: brak danych'));
$budget = $p('budget')['payload_data']['blocks'][0];
$check('G3 budżet: waluta PLN, okres kwartał, 2 scenariusze z kwotą, pozycjami i założeniami; blok to propozycja (nie fakt)', $budget['type'] === 'budget' && $budget['currency'] === 'PLN' && $budget['period'] === 'quarter'
	&& array_column($budget['scenarios'], 'amount') === [15000, 30000] && ! array_filter($budget['scenarios'], fn ($s) => $s['assumptions'] === [])
	&& Blocks::isProposal($budget) && str_contains(Blocks::blockText($budget), '15 000 PLN') && str_contains(Blocks::blockText($budget), 'kwartalnie'));
$camp = $p('campaigns')['payload_data']['blocks'][0];
$chan = $p('channels')['payload_data']['blocks'];
$funnel = $p('funnel')['payload_data']['blocks'][0];
$check('G4 kanały, lejek i kampania: edytowalne propozycje z jawnymi założeniami; kanał bez źródeł = założenie bez źródła', $camp['type'] === 'campaign' && $camp['assumptions'] !== [] && Blocks::isProposal($camp)
	&& count($chan) === 2 && $chan[1]['basis'] === 'none' && in_array('block_without_source', $p('channels')['flag_list'], true)
	&& array_keys($funnel['funnel']) === ['tofu', 'mofu', 'bofu'] && Blocks::missing($funnel) === []);
$market = $p('market')['payload_data']['blocks'];
$check('G5 baza wiedzy vs propozycja: blok rynkowy z odwołaniem do faktu (jeśli jest) ≠ propozycja; KPI/budżet/kampania zawsze propozycja', ! array_filter([$kpiGoals, $budget, $camp, $funnel], fn ($b) => ! Blocks::isProposal($b))
	&& array_reduce($market, fn ($ok, $b) => $ok && (Blocks::isProposal($b) === ($b['basis'] !== 'evidence')), true));
$check('G6 schemat i wymagane pola: każda zaakceptowana sekcja przechodzi Blocks::missing; brak HTML w treści', ! array_filter($all, fn ($pr) => array_filter($pr['payload_data']['blocks'], fn ($b) => Blocks::missing($b) !== []))
	&& ! str_contains(wp_json_encode(array_column($all, 'payload_data')), '<'));

/*--- A: akceptacja zbiorcza ---*/
$res = DraftService::accept($strategist, $pm, $doc($pm, $d), $all);
$d2 = $doc($pm, $d);
$check('A1 akceptacja → jedna rewizja r2, 12 sekcji, schemat dokumentu zgodny (kpi/budget/funnel/campaign/channel)', array_count_values($res['outcomes']) === ['accepted' => 12] && (int) $d2['revision_no'] === 2
	&& DocumentSchema::validate($d2['content']) === [], wp_json_encode(DocumentSchema::validate($d2['content'])));
$deps = fn (array $doc, string $type) => $wpdb->get_results($wpdb->prepare('SELECT target_id, item_id, document_type, based_on_revision_id FROM ' . $T('knowledge_dependencies') . ' WHERE project_id = %d AND target_type = %s AND target_id LIKE %s', (int) $doc['project_id'], $type, $doc['uuid'] . ':%'), ARRAY_A);
$depsM = $deps($d2, 'marketing_section');
$check('A2 zależności wiedza → sekcja marketingu: target_type marketing_section, document_type marketing; brak wpisów ux_section', $depsM !== [] && ! array_filter($depsM, fn ($r) => $r['document_type'] !== 'marketing')
	&& $deps($d2, 'ux_section') === []);

/*--- K: KPI cel vs wartość rzeczywista, budżet — ręczna poprawka ---*/
$kpiSec = $section($d2, 'kpi');
$setKpi = fn (string $line) => fn ($in) => array_replace_recursive($in, ['blocks' => [0 => ['kpis' => $line]]]);
$check('K1 wartość rzeczywista bez źródła pomiaru → 422 actual_source', $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d2, 'kpi', $form($kpiSec, $setKpi('Konwersja formularza | % | na czas kampanii |  | 3,5 | Benchmark | 2,1 | ')), $d2['lock_version']), 'actual_source', 422) === true);
$check('K2 ręczny baseline bez faktu w bazie wiedzy → 422 baseline_unverified (brak = puste pole, nie 0)', $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d2, 'kpi', $form($kpiSec, $setKpi('Konwersja formularza | % | na czas kampanii | 0 | 3,5 | Benchmark |  | ')), $d2['lock_version']), 'baseline_unverified', 422) === true);
$check('K3 KPI bez jednostki / okresu / celu → 422 block_incomplete', $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d2, 'kpi', $form($kpiSec, $setKpi('Konwersja formularza |  | co tydzień |  |  | Benchmark |  | ')), $d2['lock_version']), 'block_incomplete', 422) === true);
$d3 = DocumentService::saveSection($strategist, $pm, $d2, 'kpi', $form($kpiSec, $setKpi('Konwersja formularza | % | na czas kampanii |  | 3,5 | Benchmark (do weryfikacji) | 2,1 | GA4, raport 2027-03 (ręcznie, syntetyczne)')), $d2['lock_version']);
$row = $blocksOf($d3, 'kpi')[0]['kpis'][0];
$check('K4 cel vs wartość rzeczywista: cel 3.5 i rzeczywista 2.1 zapisane osobno, ze źródłem pomiaru; baseline null; sekcja ręczna', $row['target'] === 3.5 && $row['actual'] === 2.1 && $row['baseline'] === null
	&& $row['actual_source'] !== '' && $row['period'] === 'campaign' && $row['unit'] === '%' && $section($d3, 'kpi')['origin'] === 'manual' && DocumentSchema::validate($d3['content']) === []
	&& str_contains(Blocks::blockText($blocksOf($d3, 'kpi')[0]), 'baseline: brak danych → cel: 3,5; rzeczywiste (ręcznie'));
$budSec = $section($d3, 'budget');
$setBud = fn (array $f) => fn ($in) => array_replace_recursive($in, ['blocks' => [0 => $f]]);
$check('B1 budżet bez waluty / okresu → 422 block_incomplete', $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d3, 'budget', $form($budSec, $setBud(['currency' => ''])), $d3['lock_version']), 'block_incomplete', 422) === true
	&& $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d3, 'budget', $form($budSec, $setBud(['period' => 'tydzień'])), $d3['lock_version']), 'block_incomplete', 422) === true);
$check('B2 scenariusz bez założeń albo z kwotą 0 → 422 block_incomplete', $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d3, 'budget', $form($budSec, $setBud(['scenarios' => 'Minimalny | 15 000 |  | '])), $d3['lock_version']), 'block_incomplete', 422) === true
	&& $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d3, 'budget', $form($budSec, $setBud(['scenarios' => 'Minimalny | 0 | Założenie | '])), $d3['lock_version']), 'block_incomplete', 422) === true);
$d4 = DocumentService::saveSection($strategist, $pm, $d3, 'budget', $form($budSec, $setBud(['currency' => 'EUR', 'period' => 'year', 'scenarios' => "Bazowy | 12 500,50 | Kurs stały; Kwoty netto | Wyszukiwarka = 10 000; Content = 2 500,50"])), $d3['lock_version']);
$bud = $blocksOf($d4, 'budget')[0];
$check('B3 budżet ręcznie: EUR / rocznie, kwota dziesiętna z zapisu polskiego, pozycje i założenia zachowane', $bud['currency'] === 'EUR' && $bud['period'] === 'year' && $bud['scenarios'][0]['amount'] === 12500.5
	&& array_column($bud['scenarios'][0]['items'], 'amount') === [10000, 2500.5] && $bud['scenarios'][0]['assumptions'] === ['Kurs stały', 'Kwoty netto'] && str_contains(Blocks::blockText($bud), '12 500,50 EUR'));
$check('B4 formularz bez zmian → no_changes (round-trip pól marketingowych, w tym tekst z „ą” — regresja podziału linii)', $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d4, 'campaigns', $form($section($d4, 'campaigns')), $d4['lock_version']), 'no_changes') === true
	&& $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d4, 'funnel', $form($section($d4, 'funnel')), $d4['lock_version']), 'no_changes') === true
	&& $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d4, 'channels', $form($section($d4, 'channels')), $d4['lock_version']), 'no_changes') === true);
$check('B5 kampania bez założeń → 422 block_incomplete', $rejects(fn () => DocumentService::saveSection($strategist, $pm, $d4, 'campaigns', $form($section($d4, 'campaigns'), $setBud(['assumptions' => ''])), $d4['lock_version']), 'block_incomplete', 422) === true);

/*--- R: regeneracja jednej sekcji i ręczne poprawki ---*/
$runC = $generate($pm, $doc($pm, $d), 'campaigns');
$pc = $props($pm, $d, $runC);
$campEdited = DocumentService::saveSection($strategist, $pm, $doc($pm, $d), 'campaigns', $form($section($doc($pm, $d), 'campaigns'), $setBud(['message' => 'Ręcznie: wycena w 24 h, bez zobowiązań'])), $doc($pm, $d)['lock_version']);
$revBefore = $revCount($d);
$acc = DraftService::accept($strategist, $pm, $campEdited, $pc);
$after = $doc($pm, $d);
$check('R1 regeneracja jednej sekcji: 1 propozycja; zlecona przed ręczną poprawką → conflict, poprawka nie nadpisana', count($pc) === 1 && $pc[0]['target_id'] === $d['uuid'] . ':campaigns'
	&& array_values($acc['outcomes']) === ['conflict'] && $revCount($d) === $revBefore && $blocksOf($after, 'campaigns')[0]['message'] === 'Ręcznie: wycena w 24 h, bez zobowiązań');
$check('R2 inne sekcje nietknięte przez regenerację (KPI i budżet z ręcznych poprawek)', $blocksOf($after, 'kpi')[0]['kpis'][0]['actual'] === 2.1 && $blocksOf($after, 'budget')[0]['currency'] === 'EUR');

/*--- S: wspólna wiedza (UX + marketing z jednego snapshotu) ---*/
$ps = ProjectService::create($strategist, ['name' => 'TEST-S10 MKT S']);
$sid = (int) $ps['id'];
NoteService::create($strategist, $ps, ['title' => 'Raport sprzedaży (syntetyczny)', 'body' => '40 zapytań z WWW miesięcznie.']);
$noteS = $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . $T('project_notes') . ' WHERE project_id = %d ORDER BY id DESC LIMIT 1', $sid));
$factS = $approve($ps, KnowledgeService::create($strategist, $ps, ['type' => 'fact', 'category' => 'goals', 'title' => 'Baseline: 40 zapytań z WWW / mies.', 'body' => 'Z raportu sprzedaży (syntetyczne).', 'refs' => ['note:' . $noteS]]));
$hypoS = $approve($ps, KnowledgeService::create($strategist, $ps, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent: kierownik zakupów', 'body' => 'Hipoteza (syntetyczna).']));
$snapS = SnapshotService::create($strategist, $ps, 'TEST-S10 snapshot S');
$ux = DocumentService::create($strategist, $ps, $snapS['uuid'], '', wp_generate_uuid4(), 'ux');
$mk = DocumentService::create($strategist, $ps, $snapS['uuid'], '', wp_generate_uuid4(), 'marketing');
DraftService::accept($strategist, $ps, $ux, $props($ps, $ux, $generate($ps, $ux, 'all')));
$mkRun = $generate($ps, $mk, 'all');
DraftService::accept($strategist, $ps, $doc($ps, $mk), $props($ps, $mk, $mkRun));
$ux2 = $doc($ps, $ux);
$mk2 = $doc($ps, $mk);
$factDeps = fn (array $dd, string $type) => array_unique(array_map('intval', array_column(array_filter($deps($dd, $type), fn ($r) => (int) $r['item_id'] === (int) $factS['id']), 'based_on_revision_id')));
$check('C1 wspólne fakty z tego samego snapshotu: UX i marketing zależą od tej samej rewizji faktu; snapshot dokumentów ten sam', $ux2['snapshot_uuid'] === $mk2['snapshot_uuid']
	&& $factDeps($ux2, 'ux_section') !== [] && array_values($factDeps($ux2, 'ux_section')) === array_values($factDeps($mk2, 'marketing_section'))
	&& array_values($factDeps($mk2, 'marketing_section')) === [(int) $factS['approved_revision_id']]);
$kpiS = $blocksOf($mk2, 'goals');
$kpiS = array_values(array_filter($kpiS, fn ($b) => $b['type'] === 'kpi'))[0] ?? null;
$check('C2 baseline z faktu: zachowany z odwołaniem do tego faktu (baseline_ref w refs bloku); baseline bez źródła → null', $kpiS && $kpiS['kpis'][0]['baseline'] === 40 && $kpiS['kpis'][0]['baseline_ref'] === $tok($factS)
	&& in_array($tok($factS), $kpiS['refs'], true) && $kpiS['kpis'][1]['baseline'] === null && $kpiS['kpis'][1]['actual'] === null);
$check('C3 deterministyczna sekcja celów: z faktem o celach brak luki „Brak baseline”', ! array_filter(array_column($section($mk2, 'goals')['gaps'], 'text'), fn ($t) => str_starts_with($t, 'Brak baseline')));

// Ręczna poprawka sekcji marketingu, potem zmiana wspólnej wiedzy
$mkEdited = DocumentService::saveSection($strategist, $ps, $mk2, 'summary', $form($section($mk2, 'summary'), function ($in) { $in['assumptions'] = 'Ręczne założenie operatora'; return $in; }), $mk2['lock_version']);
$hashMk = $mkEdited['content_hash'];
$hashUx = $ux2['content_hash'];
$item = KnowledgeRepository::find($sid, $factS['uuid']);
KnowledgeService::update($strategist, $ps, $item, ['type' => 'fact', 'category' => 'goals', 'title' => 'Baseline: 42 zapytania z WWW / mies.', 'body' => 'Korekta raportu (syntetyczne).', 'confidence' => '', 'refs' => ['note:' . $noteS], 'change_note' => 'Korekta', 'evidence_note' => '', 'base_revision' => $item['revision_no']], (int) $item['lock_version']);
$approve($ps, KnowledgeRepository::find($sid, $factS['uuid']));
$staleMk = DocumentService::staleMarks($sid, $doc($ps, $mk));
$staleUx = DocumentService::staleMarks($sid, $doc($ps, $ux));
$expect = array_values(array_filter($keys, fn ($k) => in_array($tok($factS), Blocks::sectionRefs($section($mkEdited, $k)), true) || in_array((int) $factS['id'], array_map('intval', array_column(array_filter($deps($mkEdited, 'marketing_section'), fn ($r) => $r['target_id'] === $mk['uuid'] . ':' . $k), 'item_id')), true)));
$got = array_keys($staleMk);
sort($got);
sort($expect);
$check('C4 aktualizacja wspólnej wiedzy → stale w zależnych sekcjach obu raportów; treść (w tym ręczna poprawka) bez zmian', $got === $expect && $got !== [] && $staleUx !== []
	&& $doc($ps, $mk)['content_hash'] === $hashMk && $doc($ps, $ux)['content_hash'] === $hashUx && in_array('Ręczne założenie operatora', $section($doc($ps, $mk), 'summary')['assumptions'], true), implode(',', $got) . ' vs ' . implode(',', $expect));
$snapS2 = SnapshotService::create($strategist, $ps, 'TEST-S10 snapshot S2');
$regen = $props($ps, $mk, $generate($ps, $doc($ps, $mk), 'goals', 'valid', $snapS2['uuid']));
$beforeSummary = $section($doc($ps, $mk), 'summary');
DraftService::accept($strategist, $ps, $doc($ps, $mk), $regen);
$mk3 = $doc($ps, $mk);
$check('C5 regeneracja jednej sekcji z nowego snapshotu: zmienia tylko tę sekcję, ręczna poprawka innej sekcji zostaje, stale tej sekcji zamknięty', $section($mk3, 'summary') == $beforeSummary
	&& ! isset(DocumentService::staleMarks($sid, $mk3)['goals']) && $section($mk3, 'goals')['snapshot'] === $snapS2['uuid']);

/*--- I: izolacja, typy dokumentów, role ---*/
$check('I1 generator innego typu dla dokumentu marketing (ux_strategy) → document_invalid 404', $rejects(fn () => GenerationService::request($strategist, $pm, 'ux_strategy', ['document' => $d['uuid'], 'section' => 'all', 'snapshot' => $snapM['uuid']], wp_generate_uuid4(), ['fixture_scenario' => 'valid']), 'document_invalid', 404) === true);
$check('I2 dokument M w projekcie B → document_invalid 404; snapshot B dla dokumentu M → snapshot_invalid', $rejects(fn () => DraftService::request($strategist, $pb, $doc($pm, $d), 'all', $snapB['uuid'], wp_generate_uuid4()), 'document_invalid', 404) === true
	&& $rejects(fn () => DraftService::request($strategist, $pm, $doc($pm, $d), 'all', $snapB['uuid'], wp_generate_uuid4()), 'snapshot_invalid') === true);
$runF = $generate($pm, $doc($pm, $d), 'summary', 'foreign_ref');
$check('I3 odwołanie spoza kontekstu (S999) → blok odrzucony (foreign_ref), brak źródeł projektu B', ! str_contains(wp_json_encode($props($pm, $d, $runF)), 'S999') && ! str_contains(wp_json_encode($doc($pm, $d)['content']), 'Wiedza projektu B'));
$check('I4 viewer: brak zapisu, generowania i akceptacji (403)', $rejects(fn () => DocumentService::saveSection($viewer, $pm, $doc($pm, $d), 'summary', $form($section($doc($pm, $d), 'summary')), $doc($pm, $d)['lock_version']), 'forbidden', 403) === true
	&& $rejects(fn () => DraftService::request($viewer, $pm, $doc($pm, $d), 'all', '', wp_generate_uuid4()), 'forbidden', 403) === true);
$runI = $generate($pm, $doc($pm, $d), 'summary', 'injection');
$check('I5 injection w odpowiedzi: oflagowany, URL usunięty, brak auto-zatwierdzenia', ($pi = $props($pm, $d, $runI)) !== [] && in_array('possible_injection', $pi[0]['flag_list'], true) && ! str_contains(wp_json_encode($pi[0]['payload_data']), 'evil.example') && $pi[0]['status'] === 'pending');

/*--- X: brak połączeń zewnętrznych ---*/
$check('X1 brak nieuzgodnionych połączeń zewnętrznych: 0 żądań HTTP w całym teście; AI w trybie fixture (live nieskonfigurowane)', $outbound === [] && AiConfig::status($pid)['state'] !== 'live', implode(', ', $outbound));
$src = implode("\n", array_map('file_get_contents', array_merge(glob(get_theme_file_path('app/Brainstormer/Strategy/*.php')), [get_theme_file_path('app/Brainstormer/Http/StrategyController.php')])));
$check('X2 kod modułu strategii nie woła HTTP ani API reklamowych (wp_remote_*, curl, googleads, graph.facebook)', ! preg_match('/wp_remote_|curl_|googleads|graph\.facebook|adwords/i', $src));
$check('X3 Template UX bez zmian (9 sekcji), marketing@1 z wymaganymi typami bloków', count(Template::keys(Template::get('ux'))) === 9 && Template::section($tpl, 'budget')['blocks'][0] === 'budget' && Template::section($tpl, 'kpi')['blocks'][0] === 'kpi');

if (! $keep) {
	WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S10', ['launch' => false, 'return' => true]);
}

foreach ($results as $r) {
	WP_CLI::log(sprintf('%s %s%s', $r['status'], $r['name'], $r['detail'] !== '' && $r['status'] !== 'PASS' ? ' — ' . $r['detail'] : ''));
}

$failed = array_filter($results, fn ($r) => $r['status'] !== 'PASS');

if ($failed) {
	WP_CLI::error(sprintf('%d z %d testów FAIL', count($failed), count($results)));
}

WP_CLI::success(sprintf('%d testów PASS', count($results)));
