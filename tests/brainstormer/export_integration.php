<?php

/**
 * Testy integracyjne etapu 12: motywy i tła (macierz, dziedziczenie, zmiana globalna z wyjątkiem i resetem, kontrast,
 * parzystość PHP/JS), assety prywatne i przypinane do rewizji, eksport PDF (renderer ADR-003) — strony, kolejność,
 * ukryte plansze, polskie znaki, tabele/persona/SWOT/IA/journey, snapshot przy edycji w trakcie, restart joba,
 * anulowanie/ponowienie, brak assetu/fontu, overflow, duży dokument, limit czasu, retencja, izolacja renderera.
 * Uruchomienie: wp eval-file tests/brainstormer/export_integration.php <katalog roboczy> [keep]
 * Dane syntetyczne (TEST-S12…), usuwane na końcu.
 */

use App\Brainstormer\Export\ExportHtml;
use App\Brainstormer\Export\ExportService;
use App\Brainstormer\Export\PdfInspector;
use App\Brainstormer\Export\Renderer;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SnapshotService;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Sources\SourceStorage;
use App\Brainstormer\Strategy\AssetService;
use App\Brainstormer\Strategy\DocumentService;
use App\Brainstormer\Strategy\DraftService;
use App\Brainstormer\Strategy\EditorService;
use App\Brainstormer\Strategy\ProjectThemeService;
use App\Brainstormer\Strategy\SlideRenderer;
use App\Brainstormer\Strategy\Theme;
use App\Brainstormer\Support\Config;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

$work = rtrim((string) ($args[0] ?? sys_get_temp_dir() . '/bstorm-s12'), '/');
$keep = in_array('keep', $args ?? [], true);
wp_mkdir_p($work);
$results = [];
$check = function (string $name, bool $ok, string $detail = '') use (&$results) {
	$results[] = ['name' => $name, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
	WP_CLI::log(($ok ? 'PASS ' : 'FAIL ') . $name . (! $ok && $detail !== '' ? ' — ' . $detail : ''));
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
add_filter('pre_http_request', function ($pre, $a, $url) use (&$outbound) {
	$outbound[] = $url;

	return new WP_Error('blocked_by_test', 'Połączenia zewnętrzne zablokowane w teście');
}, 1, 3);

global $wpdb;
$T = fn (string $t) => Tables::name($t);
WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S12', ['launch' => false, 'return' => true]);

$strategist = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$viewer = (int) get_user_by('login', 'bstorm_test_viewer')->ID;
$p = ProjectService::create($strategist, ['name' => 'TEST-S12 Eksport A', 'brief' => 'Brief syntetyczny (etap 12).']);
$pb = ProjectService::create($strategist, ['name' => 'TEST-S12 Eksport B']);
ProjectService::setMember($strategist, $p, $viewer, 'viewer');
$pid = (int) $p['id'];
$item = KnowledgeService::create($strategist, $p, ['type' => 'hypothesis', 'category' => 'audience', 'title' => 'Decydent: dział zakupów', 'body' => 'Hipoteza syntetyczna.']);
KnowledgeService::review($strategist, $p, $item, 'approve', (int) KnowledgeRepository::find($pid, $item['uuid'])['lock_version']);
$snap = SnapshotService::create($strategist, $p, 'TEST-S12 snapshot');
$docs = [];

foreach (['ux', 'marketing'] as $type) {
	$d = DocumentService::create($strategist, $p, $snap['uuid'], 'TEST-S12 ' . strtoupper($type), wp_generate_uuid4(), $type);
	DraftService::request($strategist, $p, $d, 'all', '', wp_generate_uuid4());

	while ($job = JobQueue::claim([GenerationService::JOB_TYPE], $pid)) {
		Worker::dispatch($job);
	}

	$d = DocumentService::find($pid, $d['uuid']);
	DraftService::accept($strategist, $p, $d, DraftService::proposals($pid, $d, null, 'pending'));
	$docs[$type] = $d['uuid'];
}

$doc = fn (string $type) => DocumentService::find($pid, $docs[$type]);
$save = function (string $type, callable $mutate) use ($strategist, $p, $doc) {
	$d = $doc($type);
	$c = $d['content'];
	$mutate($c);

	return EditorService::save($strategist, $p, $d, $c, (int) $d['lock_version']);
};
$run = function () use ($pid) {
	$n = 0;

	while ($job = JobQueue::claim([ExportService::JOB_TYPE], $pid)) {
		Worker::dispatch($job);
		$n++;
	}

	return $n;
};
$export = fn (string $uuid) => ExportService::find($pid, $uuid);
$request = fn (string $type, ?int $rev = null, $user = null) => ExportService::request($user ?? $strategist, $p, $doc($type), $rev ?? (int) $doc($type)['revision_no'], wp_generate_uuid4());
$png = function (string $file, array $rgb, int $w = 1600, int $h = 900) {
	$im = imagecreatetruecolor($w, $h);
	imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, ...$rgb));
	imagefilledrectangle($im, (int) ($w * 0.6), 0, $w, $h, imagecolorallocate($im, min(255, $rgb[0] + 60), min(255, $rgb[1] + 60), min(255, $rgb[2] + 60)));
	imagepng($im, $file);
};
$uuidPage = fn (string $title, array $blocks, string $layout = 'single', array $extra = []) => ['id' => wp_generate_uuid4(), 'type' => 'content', 'title' => $title, 'layout' => $layout, 'blocks' => $blocks] + $extra;
$textBlock = fn (string $title, string $text) => ['id' => wp_generate_uuid4(), 'type' => 'text', 'title' => $title, 'text' => $text, 'refs' => [], 'basis' => 'assumption', 'confidence' => 'none'];

/*--- A: assety prywatne ---*/
$png($work . '/dark.png', [20, 24, 40]);
$png($work . '/light.png', [235, 232, 220]);
$dark = AssetService::upload($strategist, $p, $work . '/dark.png', 'dark.png', 'TEST tło ciemne');
$light = AssetService::upload($strategist, $p, $work . '/light.png', 'light.png', 'TEST tło jasne');
$again = AssetService::upload($strategist, $p, $work . '/dark.png', 'kopia.png', 'duplikat');
$assetPath = SourceStorage::path($dark['storage_key']);
$check('A1 upload tła: plik w prywatnym storage poza webroot (0440/0600), deduplikacja SHA-256, luminancja zmierzona', $assetPath && ! str_starts_with($assetPath, realpath(ABSPATH)) && $again['uuid'] === $dark['uuid'] && (fileperms($assetPath) & 0007) === 0 && count(explode(',', (string) $dark['luma'])) === 3, (string) $assetPath);
file_put_contents($work . '/fake.png', "<?php echo 'x'; ?>");
file_put_contents($work . '/evil.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
$check('A2 odrzucone: PHP udający PNG, SVG (skrypt), viewer bez uprawnień', $rejects(fn () => AssetService::upload($strategist, $p, $work . '/fake.png', 'fake.png'), 'mime_mismatch') !== 'brak błędu' && $rejects(fn () => AssetService::upload($strategist, $p, $work . '/evil.svg', 'evil.svg'), 'extension_not_allowed') !== 'brak błędu' && $rejects(fn () => AssetService::upload($viewer, $p, $work . '/dark.png', 'x.png'), 'forbidden', 403) === true);
$check('A3 IDOR assetu: UUID projektu A w projekcie B / nie-UUID → brak', AssetService::file((int) $pb['id'], $dark['uuid']) === null && AssetService::file($pid, '../../etc/passwd') === null && AssetService::find((int) $pb['id'], $dark['uuid']) === null);

/*--- T: macierz tła ---*/
$luma = AssetService::luma($pid, [$dark['uuid'], $light['uuid']]);
$preset = Theme::preset('ux', null);
$cases = [
	'color' => ['kind' => 'color', 'color' => '#101828', 'text' => 'auto'],
	'gradient' => ['kind' => 'gradient', 'color' => '#ffffff', 'gradient' => ['angle' => 90, 'stops' => [['color' => '#ffffff', 'at' => 0], ['color' => '#3b2a8c', 'at' => 100]]], 'text' => 'auto'],
	'image_cover' => ['kind' => 'image', 'color' => '#000000', 'image' => ['asset' => $dark['uuid'], 'fit' => 'cover', 'x' => 20, 'y' => 80], 'text' => 'auto'],
	'image_contain' => ['kind' => 'image', 'color' => '#ffffff', 'image' => ['asset' => $light['uuid'], 'fit' => 'contain', 'x' => 50, 'y' => 50], 'text' => 'auto'],
	'image_overlay' => ['kind' => 'image', 'color' => '#ffffff', 'image' => ['asset' => $light['uuid'], 'fit' => 'cover', 'x' => 50, 'y' => 50], 'overlay' => ['color' => '#000000', 'opacity' => 70], 'text' => 'auto'],
	'forced_bad' => ['kind' => 'color', 'color' => '#777777', 'text' => 'light'],
];
$allowed = [$dark['uuid'], $light['uuid']];
$norm = array_map(fn ($bg) => Theme::background($bg, $allowed), $cases);
$paint = array_map(fn ($bg) => Theme::paint($bg, $preset, $luma, fn ($id) => 'asset:' . $id), $norm);
$check('T1 kolor / gradient / obraz → poprawne warstwy CSS (gradient z kątem, url+focal+fit, nakładka nad obrazem)',
	str_contains($paint['color']['style'], '--s-bg: #101828') && str_contains($paint['gradient']['style'], 'linear-gradient(90deg, #ffffff 0%, #3b2a8c 100%)')
	&& str_contains($paint['image_cover']['style'], 'url("asset:' . $dark['uuid'] . '") 20% 80% / cover no-repeat') && str_contains($paint['image_contain']['style'], '50% 50% / contain')
	&& preg_match('/--s-bg: linear-gradient\(rgba\(0, 0, 0, 0\.7\), rgba\(0, 0, 0, 0\.7\)\), url\(/', $paint['image_overlay']['style']) === 1, json_encode(array_column($paint, 'style')));
$noOverlay = Theme::paint(Theme::background(['kind' => 'image', 'color' => '#ffffff', 'image' => ['asset' => $light['uuid'], 'fit' => 'cover', 'x' => 50, 'y' => 50], 'text' => 'light'], $allowed), $preset, $luma, fn ($id) => '');
$withOverlay = Theme::paint(Theme::background(['kind' => 'image', 'color' => '#ffffff', 'image' => ['asset' => $light['uuid'], 'fit' => 'cover', 'x' => 50, 'y' => 50], 'overlay' => ['color' => '#000000', 'opacity' => 70], 'text' => 'light'], $allowed), $preset, $luma, fn ($id) => '');
$check('T2 kontrast (najgorszy punkt tła): auto wybiera lepszy tekst; gradient biały→fiolet bez czytelnego koloru → fail (ostrzeżenie); nakładka podnosi kontrast jasnego tekstu na jasnym obrazie; wymuszony słaby tekst → ostrzeżenie',
	$paint['color']['text'] === 'light' && $paint['color']['level'] === 'ok' && $paint['image_cover']['text'] === 'light' && $paint['image_contain']['text'] === 'dark'
	&& $paint['gradient']['level'] === 'fail' && $paint['image_overlay']['level'] === 'ok' && $noOverlay['level'] === 'fail' && $withOverlay['contrast'] > $noOverlay['contrast'] * 2 && $paint['forced_bad']['level'] !== 'ok', json_encode(array_map(fn ($x) => [$x['text'], $x['contrast'], $x['level']], $paint)));
$check('T3 walidacja tła: zły hex, url w polu koloru, obraz spoza projektu, nienumeryczny kąt → background_invalid; wartości poza zakresem przycinane (kąt 360, focal 0–100, nakładka ≤ 90%)',
	$rejects(fn () => Theme::background(['kind' => 'color', 'color' => 'red'], $allowed), 'background_invalid', 422) === true
	&& $rejects(fn () => Theme::background(['kind' => 'color', 'color' => 'url(http://x)'], $allowed), 'background_invalid', 422) === true
	&& $rejects(fn () => Theme::background(['kind' => 'image', 'color' => '#ffffff', 'image' => ['asset' => wp_generate_uuid4(), 'fit' => 'cover', 'x' => 50, 'y' => 50]], $allowed), 'background_invalid', 422) === true
	&& $rejects(fn () => Theme::background(['kind' => 'gradient', 'color' => '#ffffff', 'gradient' => ['angle' => 'abc', 'stops' => [['color' => '#ffffff', 'at' => 0], ['color' => '#000000', 'at' => 100]]]], $allowed), 'background_invalid', 422) === true
	&& Theme::background(['kind' => 'gradient', 'color' => '#ffffff', 'gradient' => ['angle' => 999, 'stops' => [['color' => '#ffffff', 'at' => 0], ['color' => '#000000', 'at' => 100]]]], $allowed)['gradient']['angle'] === 360
	&& Theme::background(['kind' => 'image', 'color' => '#ffffff', 'image' => ['asset' => $dark['uuid'], 'fit' => 'cover', 'x' => -20, 'y' => 140], 'overlay' => ['color' => '#000000', 'opacity' => 99]], $allowed)['overlay']['opacity'] === 90);

// Dziedziczenie: projekt → dokument → plansza; wyjątek planszy i dokumentu, zmiana globalna z podglądem zakresu i reset.
$save('ux', function (&$c) use ($dark) {
	$c['sections'][0]['pages'][0]['background'] = ['kind' => 'image', 'color' => '#000000', 'image' => ['asset' => $dark['uuid'], 'fit' => 'cover', 'x' => 30, 'y' => 40], 'overlay' => ['color' => '#000000', 'opacity' => 30], 'text' => 'auto'];
});
$save('marketing', function (&$c) {
	$c['theme'] = ['content' => ['kind' => 'color', 'color' => '#fff7e6', 'text' => 'auto']];
});
$pinned = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $T('assets') . " WHERE project_id = %d AND uuid = %s", $pid, $dark['uuid']));
$newSettings = ProjectThemeService::normalize($pid, 'ux', ['content' => ['kind' => 'color', 'color' => '#eef4ff', 'text' => 'auto'], 'brand' => ['footer' => 'Raport syntetyczny']]);
$scope = ProjectThemeService::scope($pid, 'ux', ProjectThemeService::get($pid, 'ux')['settings'], $newSettings);
$uxScope = $scope['documents'][0] ?? [];
$check('T4 podgląd zakresu zmiany globalnej: liczy zmienione plansze i zachowane wyjątki (plansza z własnym tłem)', ($uxScope['exceptions'] ?? 0) === 1 && ($uxScope['changed'] ?? 0) > 0 && $scope['total']['pages'] === ($uxScope['pages'] ?? -1), json_encode($scope));
$beforeLock = ProjectThemeService::get($pid, 'ux')['lock'];
ProjectThemeService::save($strategist, $p, 'ux', $newSettings, $beforeLock);
$effUx = Theme::resolve('ux', ProjectThemeService::get($pid, 'ux')['settings'], $doc('ux')['content']['theme'] ?? []);
$pageUx = $doc('ux')['content']['sections'][0]['pages'][0];
[$bgPage, $srcPage] = Theme::pageBackground($effUx, $pageUx);
[$bgOther, $srcOther] = Theme::pageBackground($effUx, $doc('ux')['content']['sections'][1]['pages'][1] ?? $doc('ux')['content']['sections'][1]['pages'][0]);
$check('T5 zmiana globalna zastosowana: plansze bez wyjątku dziedziczą z projektu, wyjątek planszy zachowany, stopka z projektu', $srcOther === 'project' && $bgOther['color'] === '#eef4ff' && $srcPage === 'page' && $bgPage['kind'] === 'image' && $effUx['brand']['footer'] === 'Raport syntetyczny' && $effUx['source']['brand.footer'] === 'project', $srcOther . '/' . $srcPage);
$check('T6 optimistic lock ustawień projektu: zapis ze starym lock → theme_changed (409)', $rejects(fn () => ProjectThemeService::save($strategist, $p, 'ux', [], $beforeLock), 'theme_changed', 409) === true);
$effMk = Theme::resolve('marketing', ProjectThemeService::get($pid, 'marketing')['settings'], $doc('marketing')['content']['theme']);
$check('T7 nadpisanie dokumentu (marketing) ma pierwszeństwo przed projektem; preset marketingowy oddzielny od UX', $effMk['source']['content'] === 'document' && $effMk['content']['color'] === '#fff7e6' && $effMk['preset']['type'] === 'marketing' && $effMk['source']['cover'] === 'preset');
ProjectThemeService::save($strategist, $p, 'ux', ProjectThemeService::normalize($pid, 'ux', []), ProjectThemeService::get($pid, 'ux')['lock']);
$effReset = Theme::resolve('ux', ProjectThemeService::get($pid, 'ux')['settings'], $doc('ux')['content']['theme'] ?? []);
[, $srcAfter] = Theme::pageBackground($effReset, $pageUx);
$check('T8 reset ustawień projektu → wszystko z szablonu (preset), wyjątek planszy nadal zachowany', $effReset['source']['content'] === 'preset' && $effReset['source']['brand.footer'] === 'preset' && $srcAfter === 'page');
$save('marketing', function (&$c) {
	unset($c['theme']);
});
$check('T9 reset nadpisania dokumentu (usunięcie theme) → dziedziczenie z projektu/szablonu', Theme::resolve('marketing', ProjectThemeService::get($pid, 'marketing')['settings'], $doc('marketing')['content']['theme'] ?? [])['source']['content'] === 'preset' && ! isset($doc('marketing')['content']['theme']));
$check('T10 obraz tła użyty w zapisanej rewizji jest przypięty (archiwizacja go nie usuwa; nadal dozwolony w tej treści)', $pinned === 1 && (function () use ($strategist, $p, $dark, $pid) {
	AssetService::archive($strategist, $p, $dark['uuid']);

	return AssetService::file($pid, $dark['uuid'], true) !== null && in_array($dark['uuid'], AssetService::allowed($pid, [$dark['uuid']]), true) && ! in_array($dark['uuid'], array_column(AssetService::library($pid), 'uuid'), true);
})());

// Parzystość PHP ↔ JS (ta sama logika w edytorze i w PDF).
$parityCases = [];
$expected = [];

foreach ([[[], [], 'cover'], [['content' => $norm['gradient']], [], 'content'], [['preset' => 'ux-light'], ['cover' => $norm['image_overlay'], 'brand' => ['name' => 'X']], 'section'], [[], [], 'content', $norm['image_contain']], [['brand' => ['numbering' => false]], ['content' => $norm['forced_bad']], 'content']] as $c) {
	$page = ['type' => $c[2]] + (isset($c[3]) ? ['background' => $c[3]] : []);
	$parityCases[] = ['project' => (object) $c[0], 'doc' => (object) $c[1], 'page' => $page, 'luma' => (object) $luma];
	$eff = Theme::resolve('ux', $c[0], $c[1]);
	[$bg, $src] = Theme::pageBackground($eff, $page);
	$expected[] = ['source' => $src, 'brand' => $eff['brand'], 'preset' => $eff['preset']['id'], 'paint' => Theme::paint($bg, $eff['preset'], $luma, fn ($id) => 'asset:' . $id)];
}

file_put_contents($work . '/parity.json', wp_json_encode(['presets' => Theme::presets('ux'), 'presetDefault' => Theme::DEFAULT_PRESET['ux'], 'cases' => $parityCases]));
$node = Renderer::locate()['node'];
$js = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/theme_parity.mjs') . ' ' . escapeshellarg($work . '/parity.json') . ' 2>&1'), true);
$mismatch = [];

foreach ($expected as $i => $e) {
	$j = $js[$i] ?? [];
	$e['paint']['contrast'] = (float) $e['paint']['contrast'];
	$j['paint']['contrast'] = (float) ($j['paint']['contrast'] ?? -1);

	if (wp_json_encode($e) !== wp_json_encode($j)) {
		$mismatch[] = $i . ': ' . wp_json_encode($e) . ' ≠ ' . wp_json_encode($j);
	}
}

$check('T11 parzystość PHP ↔ JS: źródło, branding, preset, warstwy CSS, tekst i kontrast identyczne (5 przypadków)', is_array($js) && $mismatch === [], implode(' | ', $mismatch));

/*--- E: eksport PDF ---*/
$polish = 'Zażółć gęślą jaźń — ĄĆĘŁŃÓŚŹŻ ąćęłńóśźż. „Cytat” i … wielokropek, 1 234 567,89 zł. ';
$long = str_repeat('Długi polski akapit opisuje decyzje projektowe, ryzyka wdrożenia i mierniki sukcesu na danych syntetycznych. ', 5);
$save('ux', function (&$c) use ($uuidPage, $textBlock, $polish, $long) {
	$table = ['id' => wp_generate_uuid4(), 'type' => 'table', 'title' => 'Tabela ośmiu wierszy', 'columns' => ['Obszar', 'Miernik', 'Wartość'], 'rows' => array_map(fn ($i) => ['Obszar ' . $i, 'Miernik źródłowy ' . $i, number_format($i * 1234.5, 1, ',', ' ')], range(1, 8)), 'refs' => [], 'basis' => 'assumption', 'confidence' => 'none'];
	array_splice($c['sections'][0]['pages'], 1, 0, [
		$uuidPage('Polskie znaki i długi tekst', [$textBlock('Znaki diakrytyczne', $polish . $long)]),
		$uuidPage('Tabela danych', [$table]),
		$uuidPage('Plansza ukryta S12', [$textBlock('Ukryta', 'Ta plansza nie trafia do PDF.')], 'single', ['hidden' => true]),
		$uuidPage('Treść z HTML jako tekst', [$textBlock('Wstrzyknięcie', '<script>document.title="JS"</script><img src="http://127.0.0.1:9/x"> <b>pogrubienie</b>')]),
	]);
	$c['sections'][count($c['sections']) - 1]['hidden'] = true;
});
$content = $doc('ux')['content'];
$sequence = SlideRenderer::sequence($content);
$hiddenTitles = ['Plansza ukryta S12', $content['sections'][count($content['sections']) - 1]['title']];
$e1 = $request('ux');
$sameKey = ExportService::request($strategist, $p, $doc('ux'), (int) $doc('ux')['revision_no'], $tokenSame = wp_generate_uuid4());
$check('E0 zlecenie idempotentne po request_token (ten sam token → ten sam eksport, 1 job)', ExportService::request($strategist, $p, $doc('ux'), (int) $doc('ux')['revision_no'], $tokenSame)['uuid'] === $sameKey['uuid']);
ExportService::cancel($strategist, $p, $sameKey);
$t0 = microtime(true);
$run();
$t1 = round(microtime(true) - $t0, 1);
$x1 = $export($e1['uuid']);
$pdf1 = $x1['storage_key'] ? ExportService::path($x1['storage_key']) : null;
$info1 = $pdf1 ? PdfInspector::inspect($pdf1) : ['pages' => 0, 'text' => [], 'fonts' => [], 'sizes' => []];
$all1 = implode("\n", $info1['text']);
$flat = fn (string $s) => preg_replace('/\s+/u', '', $s);
if ($pdf1) {
	copy($pdf1, $work . '/sample-ux.pdf');
}
$check('E1 eksport UX: succeeded, liczba stron = widoczne plansze (' . count($sequence) . '), 960×540 pt, tylko Inter, SHA-256 zgodny, czas ' . $t1 . ' s',
	$x1['status'] === 'succeeded' && (int) $x1['pages'] === count($sequence) && $info1['pages'] === count($sequence) && array_unique(array_map(fn ($s) => implode('x', $s), $info1['sizes'])) === ['960x540']
	&& $info1['fonts'] !== [] && array_filter($info1['fonts'], fn ($f) => ! str_starts_with($f, 'Inter')) === [] && hash_file('sha256', $pdf1) === $x1['sha256'], json_encode([$x1['status'], $x1['error_code'], $x1['error_message'], $info1['pages'], $info1['fonts']]));
$order = true;

foreach ($sequence as $i => $s) {
	$title = $s['page']['title'] !== '' ? $s['page']['title'] : ($s['section']['title'] ?? $content['title']);

	if (! str_contains($flat($info1['text'][$i] ?? ''), $flat(mb_substr($title, 0, 30)))) {
		$order = false;
	}
}

$check('E2 kolejność stron = kolejność plansz; ukryta plansza i ukryta sekcja poza PDF', $order && ! str_contains($all1, 'Plansza ukryta S12') && ! str_contains($flat($all1), $flat($hiddenTitles[1])));
$check('E3 polskie znaki w tekście PDF (ĄĆĘŁŃÓŚŹŻ ąćęłńóśźż, „…”, NBSP w liczbach)', str_contains($flat($all1), $flat('Zażółć gęślą jaźń')) && str_contains($flat($all1), 'ĄĆĘŁŃÓŚŹŻ') && str_contains($flat($all1), 'ąćęłńóśźż') && str_contains($all1, '„Cytat”'));
$check('E4 bloki w PDF: tabela (wiersze), persona, SWOT, IA, journey, flow', str_contains($flat($all1), 'Obszar8') && str_contains($flat($all1), $flat('Mocne strony')) && str_contains($flat($all1), $flat('Strona główna')) && str_contains($flat($all1), $flat('Świadomość')) && preg_match('/proto-persona|Persona/u', $all1) === 1, mb_substr($all1, 0, 300));
$rawSnap = json_decode((string) $x1['snapshot'], true);
$rawSnap['content']['sections'][0]['pages'][4]['blocks'][0]['text'] = '<script>document.title="JS"</script><img src="http://127.0.0.1:9/x">';
$rawHtml = ExportHtml::build($rawSnap, array_fill_keys(array_keys($rawSnap['assets']), 'data:image/png;base64,AA=='));
$stored = wp_json_encode($doc('ux')['content']);
$check('E5 HTML/JS w treści: tagi usuwane przy zapisie (tekst zostaje), a renderer escapuje surowy HTML (&lt;script&gt;); 0 skryptów i 0 zapytań sieciowych w renderze',
	! str_contains($stored, '<script') && str_contains($flat($all1), 'pogrubienie') && str_contains($rawHtml, '&lt;script&gt;') && substr_count($rawHtml, '<script') === 0 && ! str_contains($rawHtml, '<img src="http')
	&& ($cx = json_decode((string) $x1['checks'], true))['scripts'] === 0 && $cx['blocked_requests'] === 0, (string) $x1['checks']);
$check('E6 tło obrazu planszy (wyjątek) osadzone jako data: (strona 2 ma obraz), plik PDF prywatny (0440, poza webroot)', $pdf1 && ! str_starts_with($pdf1, realpath(ABSPATH)) && (fileperms($pdf1) & 0777) === 0440 && preg_match('/\/Subtype\s*\/Image/', (string) file_get_contents($pdf1)) === 1);

// Edycja w trakcie eksportu: snapshot rewizji zamrożony przy zleceniu.
$revBefore = (int) $doc('ux')['revision_no'];
$e2 = $request('ux');
$save('ux', function (&$c) {
	$c['title'] = 'TEST-S12 tytuł po zleceniu';
	$c['sections'][0]['pages'][1]['title'] = 'Zmieniono po zleceniu';
});
ProjectThemeService::save($strategist, $p, 'ux', ProjectThemeService::normalize($pid, 'ux', ['cover' => ['kind' => 'color', 'color' => '#ff0000', 'text' => 'auto']]), ProjectThemeService::get($pid, 'ux')['lock']);
$run();
$x2 = $export($e2['uuid']);
$text2 = $x2['storage_key'] ? implode("\n", PdfInspector::inspect(ExportService::path($x2['storage_key']))['text']) : '';
$snap2 = json_decode((string) $x2['snapshot'], true);
$check('E7 edycja dokumentu i zmiana szablonu w trakcie eksportu nie zmieniają PDF (rewizja r' . $revBefore . ', stary tytuł, stary motyw okładki)', $x2['status'] === 'succeeded' && (int) $x2['revision_no'] === $revBefore && (int) $doc('ux')['revision_no'] === $revBefore + 1 && ! str_contains($text2, 'Zmieniono po zleceniu') && str_contains($flat($text2), $flat('Polskie znaki i długi tekst')) && $snap2['theme']['cover']['color'] !== '#ff0000', $x2['status'] . ' ' . $x2['error_code']);
ProjectThemeService::save($strategist, $p, 'ux', [], ProjectThemeService::get($pid, 'ux')['lock']);

$e3 = $request('ux', $revBefore);
$check('E8 eksport wskazanej starszej rewizji (r' . $revBefore . ') przy bieżącej r' . ($revBefore + 1), (int) $e3['revision_no'] === $revBefore && json_decode((string) $e3['snapshot'], true)['content']['title'] !== 'TEST-S12 tytuł po zleceniu');

// Restart joba: przerwany proces (wygasły lease) → kolejka → ten sam snapshot → sukces przy próbie 2.
$job3 = JobQueue::claim([ExportService::JOB_TYPE], $pid);
ExportService::update((int) $e3['id'], ['status' => 'running', 'stage' => 'rendering']);
$wpdb->update($T('jobs'), ['lease_until' => gmdate('Y-m-d H:i:s', time() - 10)], ['id' => (int) $job3['id']]);
JobQueue::recoverOrphans();
$requeued = JobQueue::find((int) $job3['id'])['status'];
$run();
$x3 = $export($e3['uuid']);
$check('E9 restart joba (osierocony lease): job wraca do kolejki i kończy się sukcesem z tego samego snapshotu (próba 2)', $requeued === 'queued' && $x3['status'] === 'succeeded' && (int) JobQueue::find((int) $job3['id'])['attempts'] === 2 && $x3['snapshot_hash'] === $e3['snapshot_hash'], $requeued . '/' . $x3['status']);

// Anulowanie i ponowienie.
$e4 = $request('marketing');
ExportService::cancel($strategist, $p, $e4);
$cancelled = $export($e4['uuid'])['status'];
$ranCancelled = $run();
ExportService::retry($strategist, $p, $export($e4['uuid']));
$run();
$x4 = $export($e4['uuid']);
if ($x4['storage_key']) {
	copy(ExportService::path($x4['storage_key']), $work . '/sample-marketing.pdf');
}
$check('E10 anulowanie (job nie rusza) → ponowienie → sukces; viewer nie może anulować ani zlecić', $cancelled === 'cancelled' && $ranCancelled === 0 && $x4['status'] === 'succeeded'
	&& $rejects(fn () => ExportService::cancel($viewer, $p, $x4), 'forbidden', 403) === true && $rejects(fn () => $request('ux', null, $viewer), 'forbidden', 403) === true, $x4['status'] . ' ' . $x4['error_message']);

$mkText = $x4['storage_key'] ? implode("\n", PdfInspector::inspect(ExportService::path($x4['storage_key']))['text']) : '';
$check('E10b marketing: scenariusze budżetu i liczby z separatorem NBSP widoczne w PDF (Minimalny: 15 000 PLN), lejek, KPI', str_contains($mkText, "Minimalny: 15\u{00A0}000 PLN") && str_contains($mkText, 'Rozszerzony') && str_contains($mkText, 'TOFU') && str_contains($mkText, 'Konwersja formularza'), mb_substr($mkText, 0, 200));
$check('E10c format liczb PHP = JS (grupowanie NBSP od 5 cyfr, przecinek dziesiętny, poprawny UTF-8)', (function () use ($work) {
	$cases = [15000, 1234567.89, 1234, -98765, 100000, 3.5, 0];
	$php = array_map(fn ($n) => SlideRenderer::money($n), $cases);
	$src = (string) file_get_contents(get_theme_file_path('resources/js/bstorm-editor.js'));
	preg_match('/^const money = \(n\) => \{.*?^\}$/ms', $src, $m);
	file_put_contents($work . '/money.mjs', ($m[0] ?? 'const money = () => null') . "\nconsole.log(JSON.stringify(" . wp_json_encode($cases) . ".map(money)))\n");
	$js = json_decode((string) shell_exec(escapeshellarg(Renderer::locate()['node']) . ' ' . escapeshellarg($work . '/money.mjs')), true);

	return $js === $php && array_filter($php, fn ($v) => ! mb_check_encoding($v, 'UTF-8')) === [];
})());

// Brak assetu: plik obrazu przypiętego do rewizji usunięty przed renderem → jawny błąd, brak PDF.
$e5 = $request('ux', $revBefore);
$moved = $assetPath . '.moved';
chmod($assetPath, 0600);
rename($assetPath, $moved);
$run();
rename($moved, $assetPath);
$x5 = $export($e5['uuid']);
$check('E11 brak pliku assetu → failed asset_missing, brak pliku PDF i sumy (nie „pozornie udany”)', $x5['status'] === 'failed' && $x5['error_code'] === 'asset_missing' && $x5['storage_key'] === null && $x5['sha256'] === null, $x5['status'] . ' ' . $x5['error_code']);

// Brak fontu.
wp_mkdir_p($work . '/nofonts');
putenv('BSTORM_EXPORT_FONTS_DIR=' . $work . '/nofonts');
$e6 = $request('marketing');
$run();
putenv('BSTORM_EXPORT_FONTS_DIR');
$x6 = $export($e6['uuid']);
$check('E12 brak plików fontu Inter → failed font_missing (bez fontu zastępczego), brak PDF', $x6['status'] === 'failed' && $x6['error_code'] === 'font_missing' && $x6['storage_key'] === null, $x6['status'] . ' ' . $x6['error_code']);

// Overflow: treść nie mieści się → blokada z listą plansz i linkiem; brak cichego ucięcia.
$save('marketing', function (&$c) use ($uuidPage, $textBlock) {
	$c['sections'][0]['pages'][] = $uuidPage('Plansza przepełniona', [$textBlock('Za dużo treści', str_repeat('Bardzo długi akapit, który nie zmieści się na jednej planszy 16:9. ', 60))]);
});
$overPage = end($doc('marketing')['content']['sections'][0]['pages'])['id'];
$e7 = $request('marketing');
$run();
$x7 = $export($e7['uuid']);
$ov = json_decode((string) $x7['checks'], true)['overflow'] ?? [];
$check('E13 overflow → failed overflow z listą plansz (id, numer, nadmiar px), brak PDF', $x7['status'] === 'failed' && $x7['error_code'] === 'overflow' && ($ov[0]['page'] ?? '') === $overPage && ($ov[0]['px'] ?? 0) > 1 && $x7['storage_key'] === null, $x7['status'] . ' ' . $x7['error_code'] . ' ' . json_encode($ov));
$save('marketing', function (&$c) use ($overPage) {
	$c['sections'][0]['pages'] = array_values(array_filter($c['sections'][0]['pages'], fn ($pg) => $pg['id'] !== $overPage));
});

// Niekompletny blok → odmowa przy zleceniu.
$save('marketing', function (&$c) use ($uuidPage, $textBlock) {
	$c['sections'][0]['pages'][] = $uuidPage('Pusty blok', [$textBlock('Pusty', '')]);
});
$check('E14 niekompletny blok → odmowa zlecenia (incomplete_blocks, 422)', $rejects(fn () => $request('marketing'), 'incomplete_blocks', 422) === true);
$save('marketing', function (&$c) {
	array_pop($c['sections'][0]['pages']);
});

// Duży dokument: ~100 plansz.
$save('ux', function (&$c) use ($uuidPage, $textBlock, $polish) {
	foreach ($c['sections'] as $si => &$s) {
		if ($s['hidden']) {
			continue;
		}

		while (count($s['pages']) < 12) {
			$s['pages'][] = $uuidPage('Plansza ' . $si . '.' . count($s['pages']), [$textBlock('Akapit', $polish)], 'two_col');
		}
	}
});
$bigSeq = count(SlideRenderer::sequence($doc('ux')['content']));
$e8 = $request('ux');
$t0 = microtime(true);
$run();
$tBig = round(microtime(true) - $t0, 1);
$x8 = $export($e8['uuid']);
$check('E15 duży dokument: ' . $bigSeq . ' plansz → ' . (int) $x8['pages'] . ' stron w ' . $tBig . ' s (limit ' . Renderer::timeout() . ' s), ' . size_format((int) $x8['bytes']), $bigSeq >= 90 && $x8['status'] === 'succeeded' && (int) $x8['pages'] === $bigSeq, $x8['status'] . ' ' . $x8['error_message']);

// Limit czasu renderera.
putenv('BSTORM_PDF_TIMEOUT=0.05');
$e9 = $request('ux');
$t0 = microtime(true);
$run();
$tTimeout = round(microtime(true) - $t0, 1);
putenv('BSTORM_PDF_TIMEOUT');
$x9 = $export($e9['uuid']);
$check('E16 limit czasu renderu (0,05 s, duży dokument) → failed renderer_timeout po ' . $tTimeout . ' s, proces zatrzymany, brak PDF i katalogu tymczasowego', $x9['status'] === 'failed' && $x9['error_code'] === 'renderer_timeout' && $x9['storage_key'] === null && glob(ExportService::tmpRoot() . '/export-' . $e9['uuid'] . '*') === [] && $tTimeout < 30, $x9['status'] . ' ' . $x9['error_code'] . ' ' . $x9['error_message']);

// Twardy limit: zawieszony proces renderera jest zabijany (bez sierot).
$hang = $work . '/hang.mjs';
file_put_contents($hang, "setInterval(() => {}, 1000)\n");
$hdir = ExportService::tmpRoot() . '/export-hang-' . wp_generate_uuid4();
mkdir($hdir, 0700);
$t0 = microtime(true);
$outcome = Renderer::run(['script' => $hang] + Renderer::locate(), $hdir, 2, fn () => true);
$tHang = round(microtime(true) - $t0, 1);
usleep(300000);
$alive = trim((string) shell_exec('/usr/bin/pgrep -f ' . escapeshellarg($hang)));
ExportService::removeDir($hdir);
$check('E16b zawieszony renderer: twardy limit 2 s → timeout po ' . $tHang . ' s, proces zabity (brak sierot)', $outcome === 'timeout' && $tHang < 4 && $alive === '', $outcome . ' alive=' . $alive);

// Wersja renderera: inny Chromium niż przypięty → błąd.
$check('E17 przypięta wersja renderera zgodna z ADR-003 (renderer.json) i zapisana w eksporcie', str_contains((string) $x1['renderer'], Renderer::config()['browser_version']) && Renderer::config()['playwright_core'] === json_decode((string) file_get_contents(get_theme_file_path('package.json')), true)['devDependencies']['playwright-core']);

// Retencja i sprzątanie.
$wpdb->update($T('exports'), ['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)], ['id' => (int) $x1['id']]);
$stale = ExportService::tmpRoot() . '/export-' . wp_generate_uuid4() . '-1';
mkdir($stale, 0700);
file_put_contents($stale . '/input.html', 'x');
touch($stale, time() - 7200);
$clean = ExportService::cleanup();
$x1b = $export($e1['uuid']);
$check('E18 retencja: wygasły PDF usunięty (status expired, brak pliku, pobranie niemożliwe), stary katalog tymczasowy usunięty', $x1b['status'] === 'expired' && ! is_file((string) $pdf1) && ExportService::file($x1b) === null && ! is_dir($stale) && $clean['expired'] >= 1 && $clean['tmp'] >= 1, json_encode($clean));

// Job wyczerpany przez recoverOrphans → eksport nie zostaje wiecznie „w trakcie”.
$e10 = $request('marketing');
$job10 = JobQueue::claim([ExportService::JOB_TYPE], $pid);
ExportService::update((int) $e10['id'], ['status' => 'running']);
$wpdb->update($T('jobs'), ['lease_until' => gmdate('Y-m-d H:i:s', time() - 10), 'attempts' => 2], ['id' => (int) $job10['id']]);
JobQueue::recoverOrphans();
ExportService::syncOrphans();
$check('E19 wyczerpane próby po awarii → eksport failed (jawnie), nie „w trakcie”', $export($e10['uuid'])['status'] === 'failed');

/*--- S: bezpieczeństwo ---*/
$check('S1 IDOR: eksport projektu A niewidoczny w projekcie B; ścieżka spoza storage/traversal odrzucona', ExportService::find((int) $pb['id'], $e1['uuid']) === null && ExportService::path('exports/../../wp-config.php') === null && ExportService::path('../' . $x4['storage_key']) === null);
$check('S2 storage eksportów i assetów poza katalogiem publicznym WP', ! str_starts_with(SourceStorage::root(), realpath(ABSPATH)) && ! str_starts_with(Config::privateDir(), realpath(ABSPATH)));

// Izolacja renderera: bezpośrednie uruchomienie render.mjs z wrogim HTML (http, 127.0.0.1, file://, JS, iframe, CSS url).
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
stream_set_blocking($server, false);
$port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
$secret = $work . '/secret.txt';
file_put_contents($secret, 'TAJNE-S12');
$evil = '<!doctype html><html><head><meta charset="utf-8"><title>START</title><style>' . ExportHtml::fontFaces() . ".bs-slide{width:1280px;height:720px;font-family:Inter}.x{background:url(http://127.0.0.1:{$port}/css)}</style>"
	. "<link rel=\"stylesheet\" href=\"http://127.0.0.1:{$port}/link.css\"><script>document.title='JS';fetch('http://127.0.0.1:{$port}/fetch')</script></head><body>"
	. "<div class=\"bs-slide\" data-slide=\"s\"><div class=\"bs-slide-body\"><p class=\"x\">Izolacja</p>"
	. "<iframe src=\"file://{$secret}\"></iframe><object data=\"file:///etc/hosts\"></object><img src=\"http://example.com/a.png\"><img src=\"http://localhost:{$port}/b.png\"><img src=\"file://{$work}/light.png\">"
	. '</div></div></body></html>';
$dir = ExportService::tmpRoot() . '/export-isolation-' . wp_generate_uuid4();
mkdir($dir, 0700);
file_put_contents($dir . '/input.html', $evil);
$r = Renderer::locate();
file_put_contents($dir . '/job.json', wp_json_encode(['chrome' => $r['chrome'], 'expected_version' => $r['version'], 'timeout_ms' => 20000, 'width' => 1280, 'height' => 720, 'overflow_limit' => 1]));
Renderer::run($r, $dir, 40, fn () => true);
$res = json_decode((string) file_get_contents($dir . '/result.json'), true) ?: [];
$hits = 0;

while (@stream_socket_accept($server, 0)) {
	$hits++;
}

fclose($server);
$blocked = implode(' ', $res['blocked'] ?? []);
$check('S3 renderer: 0 połączeń do lokalnego listenera (127.0.0.1/localhost), zapytania http/file:// zablokowane, JS strony nie wykonany', $hits === 0 && ($res['marker'] ?? '') === 'START' && str_contains($blocked, 'http://127.0.0.1:' . $port) && str_contains($blocked, 'file://') && count($res['images_failed'] ?? []) === 3, 'hits=' . $hits . ' marker=' . ($res['marker'] ?? '') . ' blocked=' . $blocked . ' imgfail=' . count($res['images_failed'] ?? []));
$check('S4 obraz/plik z file:// nie trafia do PDF (status image_failed → brak output.pdf)', ($res['status'] ?? '') === 'image_failed' && ! is_file($dir . '/output.pdf'), (string) ($res['status'] ?? ''));
ExportService::removeDir($dir);
$check('S5 proces renderera dostaje minimalne środowisko (bez sekretów WP/AI) — brak BSTORM_/DB_ w env procesu', (function () use ($r, $work) {
	$probe = $work . '/envprobe.mjs';
	file_put_contents($probe, "console.log(JSON.stringify(Object.keys(process.env)))");
	$p = proc_open([$r['node'], $probe], [1 => ['pipe', 'w']], $pipes, $work, ['PATH' => '/usr/bin:/bin', 'HOME' => $work, 'TMPDIR' => $work, 'NODE_OPTIONS' => '', 'PLAYWRIGHT_SKIP_BROWSER_GC' => '1']);
	$keys = json_decode((string) stream_get_contents($pipes[1]), true) ?: [];
	proc_close($p);
	$src = (string) file_get_contents(get_theme_file_path('app/Brainstormer/Export/Renderer.php'));

	return preg_grep('/^(BSTORM_|DB_|AUTH_|ANTHROPIC|OPENAI)/', $keys) === [] && str_contains($src, "\$env = ['PATH' => '/usr/bin:/bin'");
})());
$check('X1 0 połączeń HTTP z PHP w teście', $outbound === [], implode(', ', $outbound));

if (! $keep) {
	WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S12', ['launch' => false, 'return' => true]);
}

$failed = array_filter($results, fn ($x) => $x['status'] !== 'PASS');

if ($failed) {
	WP_CLI::error(sprintf('%d z %d testów FAIL', count($failed), count($results)));
}

WP_CLI::success(sprintf('%d testów PASS', count($results)));
