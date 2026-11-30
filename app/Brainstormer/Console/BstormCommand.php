<?php

namespace App\Brainstormer\Console;

use App\Brainstormer\Ai\AiConfig;
use App\Brainstormer\Auth\Roles;
use App\Brainstormer\Database\Migrator;
use App\Brainstormer\Jobs\JobQueue;
use App\Brainstormer\Jobs\Worker;
use App\Brainstormer\Sources\Limits;
use App\Brainstormer\Progress\ProgressRepository;
use App\Brainstormer\Progress\ProgressView;
use App\Brainstormer\Progress\ReportReader;
use App\Brainstormer\Support\Config;
use WP_CLI;

/**
 * Komendy operatora Brainstormer (WP-CLI, nie Acorn).
 */
class BstormCommand
{
	/**
	 * Uruchamia migracje addytywne (wykonaj backup bazy wcześniej).
	 *
	 * @subcommand migrate
	 */
	public function migrate(): void
	{
		$result = Migrator::run();

		WP_CLI::log('Zastosowane: ' . ($result['applied'] ? implode(', ', $result['applied']) : 'brak'));
		WP_CLI::log('Pominięte (już wykonane): ' . ($result['skipped'] ? implode(', ', $result['skipped']) : 'brak'));
		WP_CLI::success('Migracje zakończone.');
	}

	/**
	 * Pokazuje stan migracji.
	 *
	 * @subcommand migrate-status
	 */
	public function migrateStatus(): void
	{
		WP_CLI\Utils\format_items('table', Migrator::status(), ['migration', 'batch', 'applied_at']);
	}

	/**
	 * Import raportów z autoryzowanego katalogu albo podgląd stanu.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : import|show
	 *
	 * [--format=<format>]
	 * : table|json
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand progress
	 */
	public function progress(array $args, array $assoc): void
	{
		$action = $args[0] ?? 'show';

		if ($action === 'import') {
			if (! current_user_can(Roles::MANAGE_PROGRESS)) {
				WP_CLI::error('Import wymaga konta operatora z bstorm_manage_progress (użyj --user=<login>).');
			}

			$counts = ProgressRepository::import(ReportReader::evaluate(Config::reportsDir()), get_current_user_id());
			WP_CLI::success(sprintf('Zaimportowano: poprawne %d, niepoprawne %d, bez raportu %d.', $counts['ok'], $counts['invalid'], $counts['pending']));

			return;
		}

		$rows = array_map(fn ($s) => [
			'id' => $s['id'],
			'status' => $s['status'],
			'report' => $s['report_file'] ?? '-',
			'stale' => $s['stale'] ? 'tak' : 'nie',
			'deps' => implode(',', array_column($s['depends_on'], 'id')),
			'errors' => count($s['validation_errors']),
		], ProgressView::stages());

		WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, ['id', 'status', 'report', 'stale', 'deps', 'errors']);
	}

	/**
	 * Kolejka jobów: worker, wykonanie pojedynczego joba (proces potomny), lista, odzyskanie osieroconych.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : work|run|list|recover
	 *
	 * [<id>]
	 * : ID joba (dla run — używane wewnętrznie przez worker)
	 *
	 * [--drain]
	 * : work: zakończ, gdy kolejka jest pusta
	 *
	 * [--max-jobs=<n>]
	 * : work: maksymalna liczba jobów w tym uruchomieniu
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--timeout=<seconds>]
	 * : work: twardy limit czasu procesu parsera
	 *
	 * @subcommand jobs
	 */
	public function jobs(array $args, array $assoc): void
	{
		$action = $args[0] ?? 'list';

		if ($action === 'run') {
			$job = JobQueue::find((int) ($args[1] ?? 0));

			if (! $job || $job['status'] !== 'running') {
				WP_CLI::error('Job nie jest przejęty przez worker (status running).');
			}

			Worker::dispatch($job, microtime(true) + Limits::PARSER_TIME_BUDGET);

			return;
		}

		if ($action === 'work') {
			$timeout = max(1, (int) ($assoc['timeout'] ?? Limits::PARSER_TIMEOUT));
			$max = max(1, (int) ($assoc['max-jobs'] ?? 100));
			$drain = isset($assoc['drain']);
			$done = 0;

			while ($done < $max) {
				$job = JobQueue::claim();

				if (! $job) {
					if ($drain) {
						break;
					}

					sleep(3);
					continue;
				}

				$status = Worker::runIsolated($job, $timeout, fn ($line) => WP_CLI::log($line));
				WP_CLI::log(sprintf('job %d (%s) → %s', $job['id'], $job['type'], $status));
				$done++;
			}

			WP_CLI::success(sprintf('Wykonano jobów: %d.', $done));

			return;
		}

		if ($action === 'recover') {
			WP_CLI::success('Odzyskano osieroconych jobów: ' . JobQueue::recoverOrphans() . '.');

			return;
		}

		global $wpdb;

		$rows = $wpdb->get_results('SELECT id, project_id, type, status, attempts, max_attempts, error_code, updated_at FROM ' . \App\Brainstormer\Support\Tables::name('jobs') . ' ORDER BY id DESC LIMIT 50', ARRAY_A);
		WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, ['id', 'project_id', 'type', 'status', 'attempts', 'max_attempts', 'error_code', 'updated_at']);
	}

	/**
	 * Eksport PDF: retencja i sprzątanie (pliki PDF po okresie retencji, katalogi tymczasowe renderera > 1 h)
	 * albo diagnostyka renderera (wersje, ścieżki, fonty) — bez treści dokumentów.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : cleanup | renderer
	 *
	 * @subcommand exports
	 */
	public function exports(array $args): void
	{
		if (($args[0] ?? '') === 'cleanup') {
			$out = \App\Brainstormer\Export\ExportService::cleanup();
			WP_CLI::success(sprintf('Wygasłe PDF: %d, katalogi tymczasowe: %d.', $out['expired'], $out['tmp']));

			return;
		}

		if (($args[0] ?? '') === 'renderer') {
			try {
				$r = \App\Brainstormer\Export\Renderer::locate();
				WP_CLI::log('node: ' . $r['node']);
				WP_CLI::log('chrome: ' . basename(dirname($r['chrome'])) . '/' . basename($r['chrome']) . ' (oczekiwana wersja ' . $r['version'] . ')');
				WP_CLI::log('timeout: ' . \App\Brainstormer\Export\Renderer::timeout() . ' s');
				$missing = \App\Brainstormer\Export\ExportHtml::missingFonts();
				$missing ? WP_CLI::error('Brak fontów: ' . implode(', ', $missing)) : WP_CLI::success('Renderer i fonty dostępne.');
			} catch (\App\Brainstormer\Export\ExportError $e) {
				WP_CLI::error($e->getMessage());
			}

			return;
		}

		WP_CLI::error('Użycie: wp bstorm exports cleanup|renderer');
	}

	/**
	 * Stan AI (bez sekretów) albo test kontraktu live na syntetycznej treści.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status | contract
	 *
	 * ## EXAMPLES
	 *
	 *     wp bstorm ai status
	 *     wp bstorm ai contract   # tylko po pełnej konfiguracji live; inaczej NOT_RUN (kod 2)
	 *
	 * @subcommand ai
	 */
	public function ai(array $args): void
	{
		$status = AiConfig::status();

		if (($args[0] ?? 'status') === 'status') {
			WP_CLI::log(sprintf('tryb: %s · stan: %s · format: %s · model: %s · klucz: %s', $status['mode'], $status['state'], $status['format'] ?: '—', $status['model'] ?: '—', $status['key_present'] ? 'ustawiony' : 'brak'));
			WP_CLI::log('braki live: ' . ($status['live_missing'] ? implode(', ', $status['live_missing']) : 'brak'));

			return;
		}

		$r = \App\Brainstormer\Ai\ContractCheck::run();

		if ($r['status'] === 'NOT_RUN') {
			WP_CLI::warning('NOT_RUN: ' . lcfirst($r['message']));
			WP_CLI::halt(2);
		}

		if (isset($r['http_status'])) {
			WP_CLI::log(sprintf('HTTP %d · tokeny %d/%d · %d ms', $r['http_status'], $r['input_tokens'], $r['output_tokens'], $r['latency_ms']));
		}

		$r['status'] === 'PASS' ? WP_CLI::success('PASS kontrakt live (' . $r['message'] . ')') : WP_CLI::error('FAIL kontrakt live: ' . $r['message']);
	}

	/**
	 * Tworzy/aktualizuje konta testowe (admin aplikacji, strateg, odczyt, bez dostępu).
	 * Hasła są losowe i trafiają wyłącznie do pliku w katalogu prywatnym (chmod 600), nie na wyjście.
	 *
	 * @subcommand test-accounts
	 */
	public function testAccounts(): void
	{
		$dir = Config::privateDir();

		if (! is_dir($dir) && ! wp_mkdir_p($dir)) {
			WP_CLI::error('Nie można utworzyć katalogu prywatnego.');
		}

		chmod($dir, 0700);

		$accounts = [
			'bstorm_test_operator' => Roles::ADMIN,
			'bstorm_test_strategist' => Roles::STRATEGIST,
			'bstorm_test_viewer' => Roles::VIEWER,
			'bstorm_test_noaccess' => 'subscriber',
		];
		$out = [];

		foreach ($accounts as $login => $role) {
			$password = wp_generate_password(32, true, false);
			$user = get_user_by('login', $login);

			if ($user) {
				wp_set_password($password, $user->ID);
				$user = new \WP_User($user->ID);
				$user->set_role($role);
				$id = $user->ID;
			} else {
				$id = wp_insert_user([
					'user_login' => $login,
					'user_pass' => $password,
					'user_email' => $login . '@example.invalid',
					'role' => $role,
					'display_name' => $login,
				]);

				if (is_wp_error($id)) {
					WP_CLI::error($id->get_error_message());
				}
			}

			$out[$login] = ['id' => $id, 'role' => $role, 'password' => $password];
		}

		$file = $dir . '/test-accounts.json';
		file_put_contents($file, wp_json_encode($out, JSON_PRETTY_PRINT));
		chmod($file, 0600);

		WP_CLI::success('Konta testowe gotowe: ' . implode(', ', array_keys($accounts)) . '. Hasła zapisano w pliku prywatnym poza repozytorium.');
	}
}
