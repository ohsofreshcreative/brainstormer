<?php

/**
 * Realny odczyt PDF przez SmalotPdfExtractor (bez ekstraktora testowego) w izolowanym workerze.
 * Uruchomienie: wp eval-file tests/brainstormer/pdf_real.php <katalog_fixture> <wrapper_wp_cli>
 * Dane syntetyczne; projekt TEST-S03PDF jest usuwany na końcu.
 */

use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Sources\Limits;
use App\Brainstormer\Sources\Parsing\SmalotPdfExtractor;
use App\Brainstormer\Sources\SourceRepository;
use App\Brainstormer\Sources\SourceService;

[$fixtures, $wpCli] = [rtrim($args[0] ?? '', '/'), $args[1] ?? ''];
$results = [];
$check = function (string $name, bool $ok, string $detail = '') use (&$results) {
	$results[] = ['name' => $name, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
};

if (! SmalotPdfExtractor::available()) {
	WP_CLI::error('smalot/pdfparser nie jest zainstalowany — test NOT_RUN.');
}

$strategist = (int) get_user_by('login', 'bstorm_test_strategist')->ID;
$project = ProjectService::create($strategist, ['name' => 'TEST-S03PDF Realne PDF', 'industry' => 'Test']);
$sources = [];

foreach (['valid.pdf', 'scan.pdf', 'mixed.pdf', 'canvas.pdf', 'pages105.pdf', 'corrupt.pdf'] as $name) {
	$tmp = wp_tempnam($name);
	copy("{$fixtures}/{$name}", $tmp);
	$sources[$name] = SourceService::upload($strategist, $project, ['tmp_name' => $tmp, 'name' => $name, 'error' => UPLOAD_ERR_OK], $name, false);
}

// Worker produkcyjny: każdy job w procesie potomnym z twardym limitem czasu
$start = microtime(true);
exec(escapeshellarg($wpCli) . ' bstorm jobs work --drain --timeout=' . Limits::PARSER_TIMEOUT . ' 2>&1', $out, $code);
$elapsed = round(microtime(true) - $start, 1);

$v = fn ($n) => SourceRepository::versionById((int) SourceRepository::find((int) $project['id'], $sources[$n]['uuid'])['current_version_id']);
$d = fn ($n) => json_decode((string) $v($n)['parse_detail'], true) ?: [];
$c = fn ($n) => SourceRepository::chunks((int) $project['id'], (int) $v($n)['id'], 500);

$valid = $c('valid.pdf');
$check('R1 valid.pdf → parsed, 3 strony, tekst z numerem strony', $v('valid.pdf')['parse_status'] === 'parsed' && count(array_unique(array_column($valid, 'page'))) === 3
	&& str_contains(implode(' ', array_column($valid, 'text')), 'Obecna sytuacja'), $v('valid.pdf')['parse_status'] . ' ' . count($valid));
$check('R2 scan.pdf → unreadable, no_text_layer + ocr_unavailable', $v('scan.pdf')['parse_status'] === 'unreadable' && in_array('ocr_unavailable', $d('scan.pdf')['reasons'] ?? [], true), wp_json_encode($d('scan.pdf')['reasons'] ?? []));
$check('R3 mixed.pdf → partial, strona 2 bez tekstu', $v('mixed.pdf')['parse_status'] === 'partial' && ($d('mixed.pdf')['pages_without_text'] ?? []) === [2], $v('mixed.pdf')['parse_status']);
$plan = $d('canvas.pdf')['canvas'][1] ?? [];
$check('R4 canvas.pdf → kadry ≤ 40 MP, raster not_rendered, tekst w kadrach', $plan && $plan['tile_px_max'] <= Limits::MAX_TILE_PIXELS && $plan['raster'] === 'not_rendered'
	&& isset(json_decode($c('canvas.pdf')[0]['locator'] ?? '{}', true)['tile']), wp_json_encode($plan));
$check('R5 pages105.pdf → partial page_limit, 100 stron', $v('pages105.pdf')['parse_status'] === 'partial' && in_array('page_limit', $d('pages105.pdf')['reasons'] ?? [], true)
	&& ($d('pages105.pdf')['pages_parsed'] ?? 0) === 100, $v('pages105.pdf')['parse_status']);
$check('R6 corrupt.pdf → unreadable corrupt (bez awarii workera)', $v('corrupt.pdf')['parse_status'] === 'unreadable' && in_array('corrupt', $d('corrupt.pdf')['reasons'] ?? [], true), $v('corrupt.pdf')['parse_status']);
$check('R7 worker zakończony, czas w limicie', $code === 0 && $elapsed < 6 * Limits::PARSER_TIMEOUT, "exit={$code} {$elapsed}s");

foreach ($sources as $name => $s) {
	$ver = $v($name);
	$check("R8 {$name}: oryginał niezmieniony (sha256)", hash_file('sha256', \App\Brainstormer\Sources\SourceStorage::path($ver['storage_key'])) === $ver['sha256']);
}

WP_CLI::runcommand('eval-file ' . escapeshellarg(__DIR__ . '/cleanup_test_projects.php') . ' TEST-S03PDF', ['launch' => false]);

foreach ($results as $r) {
	WP_CLI::log("{$r['status']} {$r['name']}" . ($r['status'] !== 'PASS' ? " — {$r['detail']}" : ''));
}

$failed = count(array_filter($results, fn ($r) => $r['status'] !== 'PASS'));
$failed ? WP_CLI::error("{$failed} z " . count($results) . ' testów FAIL') : WP_CLI::success(count($results) . ' testów PASS');
