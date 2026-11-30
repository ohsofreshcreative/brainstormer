<?php

/**
 * Testy integracyjne etapu 03: projekty, członkostwo, notatki, upload, storage, parser, joby.
 * Uruchomienie: wp eval-file tests/brainstormer/sources_integration.php <katalog_fixture> [keep]
 * Fixture: php tests/brainstormer/make_source_fixtures.php <katalog>. Dane wyłącznie syntetyczne (TEST-…);
 * na końcu projekty testowe i ich pliki są usuwane (chyba że podano keep).
 *
 * Logika PDF jest sprawdzana ekstraktorem fixture (czyta syntetyczne, nieskompresowane PDF z generatora).
 * To test kontraktu parsera, nie produkcyjnej biblioteki PDF.
 */

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Projects\NoteService;
use App\Brainstormer\Projects\ProjectRepository;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Sources\Limits;
use App\Brainstormer\Sources\Parsing\ParseFailure;
use App\Brainstormer\Sources\Parsing\ParseJobHandler;
use App\Brainstormer\Sources\Parsing\PdfParser;
use App\Brainstormer\Sources\Parsing\PdfTextExtractor;
use App\Brainstormer\Sources\SourceRepository;
use App\Brainstormer\Sources\SourceService;
use App\Brainstormer\Sources\SourceStorage;
use App\Brainstormer\Support\Tables;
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

/** Ekstraktor dla syntetycznych PDF z generatora (MediaBox + operatory Tm/Tj w czystym strumieniu). */
class FixturePdfExtractor implements PdfTextExtractor
{
	private array $pages = [];

	public function open(string $path): int
	{
		$raw = (string) file_get_contents($path);

		if (! preg_match_all('#/MediaBox \[0 0 (\d+) (\d+)\][^\n]*?/Contents (\d+) 0 R#', $raw, $pages, PREG_SET_ORDER)) {
			throw new ParseFailure('corrupt');
		}

		foreach ($pages as [, $w, $h, $contentId]) {
			preg_match('#\n' . $contentId . ' 0 obj\n<< /Length \d+ >>\nstream\n(.*?)\nendstream#s', $raw, $m);
			preg_match_all('#1 0 0 1 ([\d.]+) ([\d.]+) Tm \((.*?)\) Tj#', $m[1] ?? '', $items, PREG_SET_ORDER);
			$this->pages[] = [
				'width' => (float) $w,
				'height' => (float) $h,
				'items' => array_map(fn ($i) => ['x' => (float) $i[1], 'y' => (float) $i[2], 'text' => $i[3]], $items),
				'text' => implode("\n", array_column($items, 3)),
			];
		}

		return count($this->pages);
	}

	public function page(int $index): array
	{
		return $this->pages[$index];
	}
}

ParseJobHandler::$extractorFactory = fn () => new FixturePdfExtractor();

global $wpdb;

$user = fn (string $login) => (int) get_user_by('login', $login)->ID;
$operator = $user('bstorm_test_operator');
$strategist = $user('bstorm_test_strategist');
$viewer = $user('bstorm_test_viewer');
$noaccess = $user('bstorm_test_noaccess');

$tmpFiles = [];
$file = function (string $name, ?string $as = null) use ($fixtures, &$tmpFiles) {
	$tmp = wp_tempnam($name);
	$tmpFiles[] = $tmp;
	copy($fixtures . '/' . $name, $tmp);

	return ['tmp_name' => $tmp, 'name' => $as ?? $name, 'error' => UPLOAD_ERR_OK];
};

$created = [];

/*--- Projekty ---*/
$p1 = ProjectService::create($strategist, ['name' => 'TEST-S03 Projekt A', 'company' => 'Przykład sp. z o.o.', 'industry' => 'Produkcja', 'brief' => 'Brief syntetyczny.']);
$p2 = ProjectService::create($operator, ['name' => 'TEST-S03 Projekt B', 'company' => 'Inna firma', 'industry' => 'Usługi']);
$created = [$p1, $p2];

$check('J1 utworzenie projektu: właściciel = twórca, dane trwałe', ProjectPolicy::membership($strategist, (int) $p1['id']) === 'owner'
	&& ProjectRepository::find((int) $p1['id'])['company'] === 'Przykład sp. z o.o.');
$check('J2 viewer nie tworzy projektu (403)', $expectError(fn () => ProjectService::create($viewer, ['name' => 'X']), 'forbidden') === true);
$check('J3 walidacja: pusta nazwa', $expectError(fn () => ProjectService::create($strategist, ['name' => '   ']), 'name_required') === true);

$updated = ProjectService::update($strategist, $p1, ['name' => 'TEST-S03 Projekt A2', 'company' => 'Przykład sp. z o.o.', 'industry' => 'Produkcja', 'brief' => 'Nowy brief <script>x</script>'], 1);
$check('J4 edycja z wersją: lock_version 1→2, sanitizacja HTML', (int) $updated['lock_version'] === 2 && ! str_contains($updated['brief'], '<script>'), $updated['brief']);
$check('J5 konflikt edycji (stara wersja) → 409, bez nadpisania', $expectError(fn () => ProjectService::update($strategist, $p1, ['name' => 'Nadpisanie'], 1), 'conflict') === true
	&& ProjectRepository::find((int) $p1['id'])['name'] === 'TEST-S03 Projekt A2');
$check('J6 strateg bez członkostwa nie edytuje projektu B (IDOR)', $expectError(fn () => ProjectService::update($strategist, $p2, ['name' => 'X'], 1), 'forbidden') === true
	&& ! ProjectPolicy::canView($strategist, (int) $p2['id']));

$filtered = ProjectRepository::visibleTo($operator, ['q' => 'S03 Projekt', 'industry' => 'Usługi']);
$check('J7 filtry listy (szukaj + branża)', count($filtered) === 1 && $filtered[0]['uuid'] === $p2['uuid']);
$check('J8 lista stratega zawiera tylko jego projekty', ! in_array($p2['uuid'], array_column(ProjectRepository::visibleTo($strategist, ['status' => 'all']), 'uuid'), true));

/*--- Członkostwo ---*/
$p1 = ProjectRepository::find((int) $p1['id']);
ProjectService::setMember($strategist, $p1, $viewer, 'viewer');
$check('M1 dodanie viewer → odczyt bez edycji', ProjectPolicy::canView($viewer, (int) $p1['id']) && ! ProjectPolicy::canEdit($viewer, (int) $p1['id']));
$check('M2 konto read-only nie dostanie roli edytora', $expectError(fn () => ProjectService::setMember($strategist, $p1, $viewer, 'editor'), 'role_exceeds_capability') === true);
$check('M3 konto bez dostępu do aplikacji nie zostanie członkiem', $expectError(fn () => ProjectService::setMember($strategist, $p1, $noaccess, 'viewer'), 'invalid_user') === true);
$check('M4 nie można usunąć ostatniego właściciela', $expectError(fn () => ProjectService::removeMember($strategist, $p1, $strategist), 'last_owner') === true);
$check('M5 viewer nie zarządza członkami', $expectError(fn () => ProjectService::removeMember($viewer, $p1, $strategist), 'forbidden') === true);

/*--- Notatki ---*/
$note = NoteService::create($strategist, $p1, ['title' => 'Ustalenia', 'body' => 'Treść notatki syntetycznej.']);
NoteService::update($strategist, $p1, $note, ['title' => 'Ustalenia v2', 'body' => 'Zmieniona treść.'], 1);
$check('N1 notatka: zapis i edycja z wersją', NoteService::find((int) $p1['id'], $note['uuid'])['title'] === 'Ustalenia v2');
$check('N2 konflikt notatki → 409', $expectError(fn () => NoteService::update($strategist, $p1, $note, ['title' => 'X', 'body' => 'Y'], 1), 'conflict') === true);
$check('N3 viewer nie dodaje notatek', $expectError(fn () => NoteService::create($viewer, $p1, ['title' => 'X', 'body' => 'Y']), 'forbidden') === true);
$check('N4 notatka z projektu A niewidoczna przez projekt B', NoteService::find((int) $p2['id'], $note['uuid']) === null);

/*--- Upload: walidacja ---*/
$rejections = [
	['spoof-png-as.pdf', null, 'mime_mismatch'],
	['spoof-pdf-as.png', null, 'mime_mismatch'],
	['huge.png', null, 'image_too_large'],
	['page.html', null, 'type_not_allowed'],
	['image.svg', null, 'type_not_allowed'],
	['html-as.txt', null, 'markup_not_allowed'],
	['svg-as.png', null, 'markup_not_allowed'],
	['svg-as.md', null, 'markup_not_allowed'],
	['big.txt', null, 'file_too_large'],
];

foreach ($rejections as [$name, $as, $code]) {
	$r = $expectError(fn () => SourceService::upload($strategist, $p1, $file($name, $as), '', false), $code);
	$check("U {$name} odrzucony ({$code})", $r === true, (string) $r);
}

$check('U viewer nie przesyła plików', $expectError(fn () => SourceService::upload($viewer, $p1, $file('notes.txt'), '', false), 'forbidden') === true);

$traversal = SourceService::upload($strategist, $p1, $file('notes.txt', '../../../wp-config.php/..\\..\\notatka.txt'), '', false);
$tv = SourceRepository::versionById((int) $traversal['current_version_id']);
$tvPath = SourceStorage::path($tv['storage_key']);
$check('U path traversal: nazwa oczyszczona, plik w storage pod UUID', ! str_contains($tv['original_name'], '/') && ! str_contains($tv['original_name'], '..')
	&& str_starts_with((string) $tvPath, SourceStorage::root() . '/projects/' . $p1['uuid'] . '/') && basename($tvPath) === $tv['uuid'] . '.bin', $tv['original_name']);
$check('U storage poza webrootem i uploads WP', ! str_starts_with(SourceStorage::root(), realpath(ABSPATH)) && ! str_starts_with(SourceStorage::root(), realpath(wp_upload_dir()['basedir'])));
$check('U oryginał tylko do odczytu (0440), sha256 zgodny', (fileperms($tvPath) & 0777) === 0440 && hash_file('sha256', $tvPath) === $tv['sha256'], decoct(fileperms($tvPath) & 0777));

/*--- Upload poprawnych + parsowanie przez job ---*/
$sources = [];

foreach (['valid.pdf', 'scan.pdf', 'mixed.pdf', 'canvas.pdf', 'pages105.pdf', 'corrupt.pdf', 'pixel.png'] as $name) {
	$sources[$name] = SourceService::upload($strategist, $p1, $file($name), 'TEST ' . $name, false);
}

$jobsBefore = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('jobs') . ' WHERE project_id = %d', (int) $p1['id']));
$check('Q1 każdy upload tworzy dokładnie jeden job', $jobsBefore === 8, (string) $jobsBefore);

$v = fn (string $name) => SourceRepository::versionById((int) SourceRepository::find((int) $p1['id'], $sources[$name]['uuid'])['current_version_id']);
$again = JobQueue::enqueue((int) $p1['id'], SourceService::JOB_TYPE, SourceService::jobKey($v('valid.pdf')), ['version_id' => (int) $v('valid.pdf')['id']], $strategist);
$check('Q2 ponowne zlecenie tego samego klucza = ten sam job (idempotencja)', (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('jobs') . ' WHERE project_id = %d', (int) $p1['id'])) === 8);

// Wykonanie jobów w procesie (bez procesu potomnego — ten test dotyczy logiki; izolacja/timeout: http_sources.sh)
$ran = 0;

while (($job = JobQueue::claim([SourceService::JOB_TYPE], (int) $p1['id'])) && $ran < 50) {
	Worker::dispatch($job, microtime(true) + Limits::PARSER_TIME_BUDGET);
	$ran++;
}

$status = fn (string $name) => $v($name)['parse_status'];
$detail = fn (string $name) => json_decode((string) $v($name)['parse_detail'], true) ?: [];
$chunks = fn (string $name) => SourceRepository::chunks((int) $p1['id'], (int) $v($name)['id'], 500);

$valid = $chunks('valid.pdf');
$check('P1 poprawny PDF → parsed, tekst ze stroną', $status('valid.pdf') === 'parsed' && count($valid) === 3 && json_decode($valid[1]['locator'], true)['p'] === 2
	&& str_contains($valid[1]['text'], 'Obecna sytuacja'), $status('valid.pdf') . ' ' . count($valid));
$check('P2 skan bez tekstu → unreadable, jawny brak OCR', $status('scan.pdf') === 'unreadable' && in_array('no_text_layer', $detail('scan.pdf')['reasons'], true)
	&& in_array('ocr_unavailable', $detail('scan.pdf')['reasons'], true));
$check('P3 mieszany → partial, strona bez tekstu wskazana', $status('mixed.pdf') === 'partial' && $detail('mixed.pdf')['pages_without_text'] === [2]);

$canvasDetail = $detail('canvas.pdf');
$plan = $canvasDetail['canvas'][1] ?? [];
$canvasChunks = $chunks('canvas.pdf');
$locs = array_map(fn ($c) => json_decode($c['locator'], true), $canvasChunks);
$check('P4 canvas 20000×12000 pt: plan kadrów ≤ 40 MP/kadr, bez rasteryzacji', $plan && $plan['tile_px_max'] <= Limits::MAX_TILE_PIXELS && $plan['page_px_at_dpi'] > 1_000_000_000
	&& $plan['raster'] === 'not_rendered' && $plan['tiles'] <= Limits::MAX_TILES_PER_PAGE, wp_json_encode($plan));
$check('P5 canvas: tekst w kadrach z obszarem (lokalizacja)', count($canvasChunks) >= 5 && isset($locs[0]['tile'], $locs[0]['bbox'])
	&& str_contains(implode(' ', array_column($canvasChunks, 'text')), 'Customer Journey'), count($canvasChunks) . ' fragmentów');
$check('P6 canvas: brak pliku bitmapy w storage', count(glob(SourceStorage::root() . '/projects/' . $p1['uuid'] . '/*')) === count(glob(SourceStorage::root() . '/projects/' . $p1['uuid'] . '/*.bin')));
$check('P7 105 stron → partial page_limit, odczyt 100', $status('pages105.pdf') === 'partial' && in_array('page_limit', $detail('pages105.pdf')['reasons'], true)
	&& $detail('pages105.pdf')['pages_parsed'] === 100 && $v('pages105.pdf')['page_count'] == 105);
$check('P8 uszkodzony PDF → unreadable (corrupt), job failed bez ponowień', $status('corrupt.pdf') === 'unreadable' && in_array('corrupt', $detail('corrupt.pdf')['reasons'], true)
	&& JobQueue::findByKey((int) $p1['id'], SourceService::jobKey($v('corrupt.pdf')))['status'] === 'failed');
$check('P9 obraz → unreadable z brakiem OCR i wymiarami', $status('pixel.png') === 'unreadable' && $detail('pixel.png')['width'] === 1 && in_array('ocr_unavailable', $detail('pixel.png')['reasons'], true));

$notes = SourceService::upload($strategist, $p1, $file('notes.txt'), 'TEST notes', false);
$notesVersion = SourceRepository::versionById((int) $notes['current_version_id']);
$job = JobQueue::claim([SourceService::JOB_TYPE], (int) $p1['id']);
Worker::dispatch($job, microtime(true) + 30);
$notesChunks = SourceRepository::chunks((int) $p1['id'], (int) $notesVersion['id'], 100);
$check('P10 TXT: fragmenty ≤ limit, zakres wierszy, polskie znaki', count($notesChunks) >= 2 && isset(json_decode($notesChunks[0]['locator'], true)['lines'])
	&& str_contains($notesChunks[1]['text'] . $notesChunks[0]['text'], 'Zażółć gęślą jaźń') && max(array_column($notesChunks, 'char_count')) <= Limits::FRAGMENT_CHARS);

// Budżet czasu (deadline w przeszłości) → partial time_budget
$budget = (new PdfParser(new FixturePdfExtractor(), microtime(true) - 1))->parse($fixtures . '/valid.pdf');
$check('P11 budżet czasu parsera → partial time_budget', in_array('time_budget', $budget->reasons, true) && $budget->chunks === []);

/*--- Ponowienie bez duplikatów, oryginał niezmienny ---*/
$validVersion = $v('valid.pdf');
$before = SourceRepository::chunkCount((int) $validVersion['id']);
$shaBefore = hash_file('sha256', SourceStorage::path($validVersion['storage_key']));
SourceService::retryParse($strategist, $p1, $validVersion);
$retryJob = JobQueue::findByKey((int) $p1['id'], SourceService::jobKey($validVersion));
$claimed = JobQueue::claim([SourceService::JOB_TYPE], (int) $p1['id']);
Worker::dispatch($claimed, microtime(true) + 30);
$check('R1 ponowienie: ten sam job, ta sama liczba fragmentów', (int) $retryJob['id'] === (int) $again['id'] && SourceRepository::chunkCount((int) $validVersion['id']) === $before
	&& (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('jobs') . ' WHERE idempotency_key = %s', SourceService::jobKey($validVersion))) === 1, "{$before}");
$check('R2 oryginał niezmieniony po parsowaniu', hash_file('sha256', SourceStorage::path($validVersion['storage_key'])) === $shaBefore && $shaBefore === $validVersion['sha256']);

/*--- Joby: osierocenie, cudzy projekt ---*/
$orphanKey = 'test-orphan-' . wp_generate_uuid4();
$orphan = JobQueue::enqueue((int) $p1['id'], 'test_noop', $orphanKey, [], $strategist, 2);
$wpdb->update(Tables::name('jobs'), ['status' => 'running', 'attempts' => 1, 'lease_until' => JobQueue::now(-10)], ['id' => (int) $orphan['id']]);
JobQueue::recoverOrphans();
$o1 = JobQueue::find((int) $orphan['id']);
$wpdb->update(Tables::name('jobs'), ['status' => 'running', 'attempts' => 2, 'lease_until' => JobQueue::now(-10)], ['id' => (int) $orphan['id']]);
JobQueue::recoverOrphans();
$o2 = JobQueue::find((int) $orphan['id']);
$check('J9 osierocony job (restart workera) → kolejka, po limicie prób → failed', $o1['status'] === 'queued' && $o1['error_code'] === 'orphaned' && $o2['status'] === 'failed');

$foreign = JobQueue::enqueue((int) $p2['id'], SourceService::JOB_TYPE, 'test-foreign-' . wp_generate_uuid4(), ['version_id' => (int) $validVersion['id']], $operator);
$wpdb->update(Tables::name('jobs'), ['status' => 'running', 'attempts' => 1], ['id' => (int) $foreign['id']]);
ParseJobHandler::handle(JobQueue::find((int) $foreign['id']));
$check('J10 job projektu B nie przetworzy wersji z projektu A', JobQueue::find((int) $foreign['id'])['error_code'] === 'invalid_target');

/*--- IDOR, cofnięcie członkostwa ---*/
$check('I1 materiał projektu A nie istnieje w kontekście projektu B', SourceRepository::find((int) $p2['id'], $sources['valid.pdf']['uuid']) === null
	&& SourceRepository::version((int) $p2['id'], (int) $sources['valid.pdf']['id'], 1) === null);
$check('I2 viewer-członek widzi projekt A, nie widzi B', ProjectPolicy::canView($viewer, (int) $p1['id']) && ! ProjectPolicy::canView($viewer, (int) $p2['id']));
ProjectService::removeMember($strategist, $p1, $viewer);
$check('I3 po cofnięciu członkostwa viewer traci dostęp do projektu i plików', ! ProjectPolicy::canView($viewer, (int) $p1['id']));

/*--- Wersje ---*/
$v2 = SourceService::addVersion($strategist, $p1, SourceRepository::find((int) $p1['id'], $sources['valid.pdf']['uuid']), $file('mixed.pdf'), false);
$check('V1 nowa wersja: numer 2, v1 zachowana z tekstem', (int) $v2['version_no'] === 2 && SourceRepository::chunkCount((int) $validVersion['id']) === $before
	&& (int) SourceRepository::find((int) $p1['id'], $sources['valid.pdf']['uuid'])['current_version_id'] === (int) $v2['id']);
$check('V2 nowa wersja innego rodzaju odrzucona', $expectError(fn () => SourceService::addVersion($strategist, $p1, SourceRepository::find((int) $p1['id'], $sources['valid.pdf']['uuid']), $file('notes.txt'), false), 'kind_mismatch') === true);

/*--- Usuwanie, referencje, archiwizacja ---*/
$used = SourceRepository::find((int) $p1['id'], $sources['canvas.pdf']['uuid']);
$wpdb->insert(Tables::name('source_references'), ['project_id' => (int) $p1['id'], 'source_id' => (int) $used['id'], 'ref_type' => 'test', 'ref_id' => 'k1', 'created_at' => current_time('mysql', true)]);
$check('D1 materiał używany nie może zostać usunięty (409)', $expectError(fn () => SourceService::delete($strategist, $p1, $used), 'source_in_use') === true && SourceRepository::find((int) $p1['id'], $used['uuid']) !== null);
$wpdb->delete(Tables::name('source_references'), ['source_id' => (int) $used['id']]);

$toDelete = SourceRepository::find((int) $p1['id'], $sources['valid.pdf']['uuid']);
$paths = array_map(fn ($ver) => SourceStorage::root() . '/' . $ver['storage_key'], SourceRepository::versions((int) $p1['id'], (int) $toDelete['id']));
SourceService::delete($strategist, $p1, $toDelete);
$d2 = [
	'files' => ! array_filter($paths, 'file_exists'),
	'chunks' => SourceRepository::chunkCount((int) $validVersion['id']) === 0,
	'hidden' => SourceRepository::find((int) $p1['id'], $toDelete['uuid']) === null,
	'audit' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('activity_events') . " WHERE action = 'source.delete' AND object_id = %s", $toDelete['uuid'])) === 1,
];
$check('D2 usunięcie: pliki wszystkich wersji i fragmenty usunięte, audyt zapisany', ! in_array(false, $d2, true), wp_json_encode($d2));

ProjectService::setStatus($strategist, ProjectRepository::find((int) $p1['id']), 'archived');
$check('D3 projekt zarchiwizowany: upload zablokowany', $expectError(fn () => SourceService::upload($strategist, ProjectRepository::find((int) $p1['id']), $file('notes.txt'), '', false), 'project_archived') === true);

/*--- Sprzątanie ---*/
foreach ($tmpFiles as $tmp) {
	if (is_file($tmp)) {
		unlink($tmp);
	}
}

if (! $keep) {
	foreach ($created as $project) {
		$pid = (int) $project['id'];

		foreach ($wpdb->get_col($wpdb->prepare('SELECT storage_key FROM ' . Tables::name('source_versions') . ' WHERE project_id = %d', $pid)) as $key) {
			SourceStorage::delete($key);
		}

		$dir = SourceStorage::root() . '/projects/' . $project['uuid'];

		if (is_dir($dir) && count(scandir($dir)) === 2) {
			rmdir($dir);
		}

		foreach (['source_chunks', 'source_versions', 'sources', 'source_references', 'project_notes', 'project_members', 'jobs', 'activity_events'] as $table) {
			$wpdb->delete(Tables::name($table), ['project_id' => $pid]);
		}

		$wpdb->delete(Tables::name('projects'), ['id' => $pid]);
	}
}

$failed = array_filter($results, fn ($r) => $r['status'] !== 'PASS');

foreach ($results as $r) {
	WP_CLI::log(sprintf('%s %s%s', $r['status'], $r['name'], $r['detail'] !== '' && $r['status'] !== 'PASS' ? ' — ' . $r['detail'] : ''));
}

if ($failed) {
	WP_CLI::error(sprintf('%d z %d testów FAIL', count($failed), count($results)));
}

WP_CLI::success(sprintf('%d testów PASS', count($results)));
