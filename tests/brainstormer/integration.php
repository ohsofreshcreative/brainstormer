<?php

/**
 * Testy integracyjne etapu 01 (role, polityka projektu, walidacja raportów).
 * Uruchomienie: wp eval-file tests/brainstormer/integration.php <katalog_fixture_w_scratch>
 * Tworzy wyłącznie syntetyczne projekty z prefiksem TEST- i usuwa je na końcu.
 */

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Auth\Roles;
use App\Brainstormer\Progress\ReportReader;
use App\Brainstormer\Support\Config;
use App\Brainstormer\Support\Tables;

$fixtureDir = $args[0] ?? null;
$results = [];

$check = function (string $name, bool $ok, string $detail = '') use (&$results) {
	$results[] = ['name' => $name, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
};

$user = fn (string $login) => (int) get_user_by('login', $login)->ID;

global $wpdb;

$operator = $user('bstorm_test_operator');
$strategist = $user('bstorm_test_strategist');
$viewer = $user('bstorm_test_viewer');
$noaccess = $user('bstorm_test_noaccess');

// Capabilities ról
$check('R1 viewer: dostęp i odczyt, bez edycji i zapisu statusu', user_can($viewer, Roles::ACCESS) && user_can($viewer, Roles::READ_PROJECT)
	&& ! user_can($viewer, Roles::EDIT_PROJECT) && ! user_can($viewer, Roles::MANAGE_PROGRESS) && ! user_can($viewer, Roles::CREATE_PROJECTS));
$check('R2 strateg: edycja, bez zapisu statusu i zarządzania wszystkimi projektami', user_can($strategist, Roles::EDIT_PROJECT)
	&& ! user_can($strategist, Roles::MANAGE_PROGRESS) && ! user_can($strategist, Roles::MANAGE_PROJECTS));
$check('R3 operator (bstorm_admin): zapis statusu', user_can($operator, Roles::MANAGE_PROGRESS) && user_can($operator, Roles::MANAGE_PROJECTS));
$check('R4 subscriber bez dostępu', ! user_can($noaccess, Roles::ACCESS));

// Polityka projektu na syntetycznych projektach
$now = current_time('mysql', true);
$projects = [];

foreach (['TEST-P1', 'TEST-P2'] as $name) {
	$wpdb->insert(Tables::name('projects'), [
		'uuid' => wp_generate_uuid4(), 'name' => $name, 'created_by' => $operator, 'created_at' => $now, 'updated_at' => $now,
	]);
	$projects[$name] = (int) $wpdb->insert_id;
}

[$p1, $p2] = array_values($projects);

foreach ([[$strategist, 'editor'], [$viewer, 'editor'], [$noaccess, 'owner']] as [$uid, $role]) {
	$wpdb->insert(Tables::name('project_members'), ['project_id' => $p1, 'user_id' => $uid, 'role' => $role, 'created_at' => $now]);
}

$check('P1 strateg-członek edytuje P1', ProjectPolicy::canEdit($strategist, $p1));
$check('P2 strateg nie widzi i nie edytuje P2 (IDOR)', ! ProjectPolicy::canView($strategist, $p2) && ! ProjectPolicy::canEdit($strategist, $p2));
$check('P3 viewer z członkostwem editor nadal tylko odczyt', ProjectPolicy::canView($viewer, $p1) && ! ProjectPolicy::canEdit($viewer, $p1));
$check('P4 konto bez capability nie ma dostępu mimo członkostwa owner', ! ProjectPolicy::canView($noaccess, $p1) && ! ProjectPolicy::canEdit($noaccess, $p1));
$check('P5 operator widzi i edytuje wszystkie projekty', ProjectPolicy::canEdit($operator, $p1) && ProjectPolicy::canEdit($operator, $p2));
$check('P6 strateg editor nie zarządza członkami', ! ProjectPolicy::canManageMembers($strategist, $p1));
$check('P7 nieistniejący projekt odrzucony', ! ProjectPolicy::canView($operator, 999999999) && ! ProjectPolicy::canView($strategist, 0));

$wpdb->delete(Tables::name('project_members'), ['project_id' => $p1, 'user_id' => $strategist]);
$check('P8 cofnięcie członkostwa odbiera dostęp', ! ProjectPolicy::canView($strategist, $p1));

$wpdb->query('DELETE FROM ' . Tables::name('project_members') . ' WHERE project_id IN (' . $p1 . ',' . $p2 . ')');
$wpdb->query('DELETE FROM ' . Tables::name('projects') . ' WHERE id IN (' . $p1 . ',' . $p2 . ')');
$check('P9 sprzątanie danych testowych', ! $wpdb->get_var('SELECT COUNT(*) FROM ' . Tables::name('projects') . ' WHERE id IN (' . $p1 . ',' . $p2 . ')'));

// Walidacja raportów na fixture
if ($fixtureDir && is_dir($fixtureDir)) {
	$s = ReportReader::evaluate($fixtureDir);
	$check('V1 brak raportu = pending', $s['05']['status'] === 'pending' && $s['05']['report_file'] === null);
	$check('V2 uszkodzony JSON = invalid', $s['01']['status'] === 'invalid', implode(' | ', $s['01']['validation_errors']));
	$check('V3 done z kryterium FAIL = invalid', $s['02']['status'] === 'invalid', implode(' | ', $s['02']['validation_errors']));
	$check('V4 done bez pliku MD = invalid', $s['03']['status'] === 'invalid', implode(' | ', $s['03']['validation_errors']));
	$check('V5 poprawny raport running = running', $s['04']['status'] === 'running', implode(' | ', $s['04']['validation_errors']));
	$check('V6 stage_id niezgodny z plikiem = invalid', $s['06']['status'] === 'invalid');
	$check('V7 symlink poza katalog = traktowany jak brak raportu', $s['07']['status'] === 'pending');
	$check('V8 raport > 512 KiB = invalid', $s['08']['status'] === 'invalid');
	$check('V9 poprawny raport done z MD = done', $s['00']['status'] === 'done', implode(' | ', $s['00']['validation_errors']));
	$check('V10 brak bramek G = invalid', $s['09']['status'] === 'invalid');
	$check('V11 treść HTML w summary oczyszczona', ! str_contains((string) $s['04']['summary'], '<script'));
} else {
	$check('V0 katalog fixture', false, 'brak argumentu');
}

// Raporty rzeczywiste (autoryzowane źródło)
$real = ReportReader::evaluate(Config::reportsDir());
$check('A1 rzeczywisty STAGE-00 = done', $real['00']['status'] === 'done', implode(' | ', $real['00']['validation_errors']));
$check('A2 etapy bez raportów = pending (nie done/0%)', count(array_filter($real, fn ($r) => $r['report_file'] === null && $r['status'] === 'pending')) >= 1);

WP_CLI::log(wp_json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

$failed = array_filter($results, fn ($r) => $r['status'] !== 'PASS');

if ($failed) {
	WP_CLI::error(count($failed) . ' testów FAIL');
}

WP_CLI::success(count($results) . ' testów PASS');
