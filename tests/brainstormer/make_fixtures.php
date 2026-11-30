<?php

/**
 * Tworzy syntetyczne raporty STAGE-XX do testów walidacji (poza repozytorium).
 * Uruchomienie: php tests/brainstormer/make_fixtures.php <katalog_docelowy>
 */

$dir = $argv[1] ?? exit("Podaj katalog docelowy.\n");

if (! is_dir($dir)) {
	mkdir($dir, 0700, true);
}

foreach (glob($dir . '/*') as $old) {
	unlink($old);
}

$base = function (string $id, string $status, string $criterionStatus = 'PASS'): array {
	$criteria = [['id' => 'C1', 'status' => $criterionStatus, 'evidence' => ['fixture'], 'reason' => null]];

	foreach (range(1, 9) as $g) {
		$criteria[] = ['id' => 'G' . $g, 'status' => 'PASS', 'evidence' => ['fixture'], 'reason' => null];
	}

	return [
		'stage_id' => $id,
		'status' => $status,
		'scope' => 'local',
		'live_status' => 'not_configured',
		'summary' => 'Raport syntetyczny ' . $id,
		'changed_files' => [],
		'criteria' => $criteria,
		'tests' => [['name' => 'fixture', 'command' => 'n/a', 'exit_code' => 0, 'mode' => 'fixture', 'status' => 'PASS', 'evidence' => []]],
		'migrations' => ['applied' => [], 'backup_evidence' => null, 'restore_evidence' => null],
		'blockers' => [],
		'risks' => [],
		'resume' => ['next_step' => 'n/a', 'checkpoint' => null],
		'runtime' => ['model_requested' => null, 'model_resolved' => null, 'effort_requested' => null, 'effort_resolved' => null],
		'deployed' => false,
	];
};

$put = fn (string $name, $data) => file_put_contents($dir . '/' . $name, is_string($data) ? $data : json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

$put('STAGE-00.json', $base('00', 'done'));
$put('STAGE-00.md', "# fixture\n");
$put('STAGE-01.json', '{"stage_id": "01", "status": "done", ');
$put('STAGE-02.json', $base('02', 'done', 'FAIL'));
$put('STAGE-02.md', "# fixture\n");
$put('STAGE-03.json', $base('03', 'done'));
$running = $base('04', 'running', 'NOT_RUN');
$running['summary'] = '<script>alert(1)</script>W toku';
$put('STAGE-04.json', $running);
$put('STAGE-06.json', $base('99', 'done'));
$put('STAGE-06.md', "# fixture\n");
$outside = dirname($dir) . '/outside-STAGE-07.json';
file_put_contents($outside, json_encode($base('07', 'done')));
@unlink($dir . '/STAGE-07.json');
symlink($outside, $dir . '/STAGE-07.json');
$big = $base('08', 'running');
$big['summary'] = str_repeat('x', 600000);
$put('STAGE-08.json', $big);
$noGates = $base('09', 'running');
$noGates['criteria'] = [['id' => 'C1', 'status' => 'PASS']];
$put('STAGE-09.json', $noGates);

echo "Fixtures: {$dir}\n";
