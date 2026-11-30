<?php

namespace App\Brainstormer\Jobs;

use App\Brainstormer\Ai\GenerationJobHandler;
use App\Brainstormer\Ai\GenerationService;
use App\Brainstormer\Export\ExportJobHandler;
use App\Brainstormer\Export\ExportService;
use App\Brainstormer\Sources\Limits;
use App\Brainstormer\Sources\Parsing\ParseJobHandler;
use App\Brainstormer\Sources\SourceService;

/**
 * Wykonanie jobów (ADR-001 §5).
 * - CLI (`wp bstorm jobs work`): każdy job w osobnym procesie PHP z limitem pamięci i twardym timeoutem
 *   (proces zabijany), heartbeat odnawia lease.
 * - WP-Cron (zapas, gdy worker nie działa): jeden job na tick w procesie, z budżetem czasu parsera;
 *   przerwanie procesu kończy się wygaśnięciem lease i odzyskaniem joba.
 */
class Worker
{
	public const CRON_HOOK = 'bstorm_run_jobs';

	public static function register(): void
	{
		add_filter('cron_schedules', function (array $schedules) {
			$schedules['bstorm_minute'] = ['interval' => 60, 'display' => 'Brainstormer — co minutę'];

			return $schedules;
		});

		add_action(self::CRON_HOOK, [self::class, 'cronTick']);

		add_action('init', function () {
			if (get_option('bstorm_schema_version') && ! wp_next_scheduled(self::CRON_HOOK)) {
				wp_schedule_event(time() + 60, 'bstorm_minute', self::CRON_HOOK);
			}
		});
	}

	/** Wykonanie joba w bieżącym procesie (proces potomny CLI albo WP-Cron). */
	public static function dispatch(array $job, ?float $deadline = null): void
	{
		match ($job['type']) {
			SourceService::JOB_TYPE => ParseJobHandler::handle($job, $deadline),
			GenerationService::JOB_TYPE => GenerationJobHandler::handle($job, $deadline),
			ExportService::JOB_TYPE => ExportJobHandler::handle($job, $deadline),
			default => JobQueue::fail((int) $job['id'], 'unknown_type', 'Nieznany typ joba.', false),
		};
	}

	public static function cronTick(): void
	{
		ExportService::cleanup(); // retencja PDF i sprzątanie katalogów tymczasowych renderera

		$job = JobQueue::claim();

		if (! $job) {
			return;
		}

		if (function_exists('set_time_limit')) {
			set_time_limit($job['type'] === ExportService::JOB_TYPE ? (int) ceil(\App\Brainstormer\Export\Renderer::timeout()) + 40 : Limits::PARSER_TIMEOUT);
		}

		self::dispatch($job, microtime(true) + Limits::PARSER_TIME_BUDGET);
	}

	/**
	 * Wykonuje przejęty job w procesie potomnym. Zwraca: succeeded|failed|queued|timeout|crashed.
	 */
	public static function runIsolated(array $job, int $timeout, ?callable $log = null): string
	{
		if ($job['type'] === ExportService::JOB_TYPE) {
			// Eksport: przygotowanie + renderer (własny twardy limit) + kontrola PDF.
			$timeout = max($timeout, (int) ceil(\App\Brainstormer\Export\Renderer::timeout()) + 40);
		}

		$command = [PHP_BINARY, '-d', 'memory_limit=' . Limits::PARSER_MEMORY, '-d', 'max_execution_time=0'];

		$socket = (string) ini_get('mysqli.default_socket');

		if ($socket !== '') {
			array_push($command, '-d', 'mysqli.default_socket=' . $socket);
		}

		array_push($command, (string) ($GLOBALS['argv'][0] ?? 'wp'), 'bstorm', 'jobs', 'run', (string) $job['id'], '--path=' . untrailingslashit(ABSPATH), '--quiet');

		$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);

		if (! is_resource($process)) {
			$status = JobQueue::fail((int) $job['id'], 'spawn_failed', 'Nie udało się uruchomić procesu parsera.', true);
			self::afterProcessFailure($job, $status, 'crashed');

			return 'crashed';
		}

		fclose($pipes[0]);
		stream_set_blocking($pipes[2], false);

		$start = microtime(true);
		$lastBeat = $start;
		$stderr = '';
		$outcome = null;

		while (true) {
			$state = proc_get_status($process);
			$stderr .= (string) stream_get_contents($pipes[2]);
			$stderr = substr($stderr, -2000);

			if (! $state['running']) {
				break;
			}

			if (microtime(true) - $start > $timeout) {
				proc_terminate($process, 9);
				$outcome = 'timeout';
				break;
			}

			if (microtime(true) - $lastBeat > 10) {
				JobQueue::heartbeat((int) $job['id'], max(JobQueue::LEASE_SECONDS, $timeout + 30));
				$lastBeat = microtime(true);
			}

			usleep(200_000);
		}

		fclose($pipes[2]);
		proc_close($process);

		$after = JobQueue::find((int) $job['id']);

		if ($after && $after['status'] === 'running') {
			$reason = $outcome ?? 'crashed';
			$what = match ($job['type']) { GenerationService::JOB_TYPE => 'Proces generowania', ExportService::JOB_TYPE => 'Proces eksportu PDF', default => 'Parser' };
			$message = $reason === 'timeout'
				? sprintf('%s przekroczył limit czasu %d s i został zatrzymany.', $what, $timeout)
				: $what . ' zakończył się błędem.';
			$status = JobQueue::fail((int) $job['id'], $reason, $message, true);
			self::afterProcessFailure($job, $status, $reason);

			if ($log) {
				$log(sprintf('job %d: %s → %s', $job['id'], $reason, $status));
			}

			return $reason;
		}

		return $after['status'] ?? 'missing';
	}

	private static function afterProcessFailure(array $job, string $status, string $reason): void
	{
		if ($job['type'] === SourceService::JOB_TYPE && ($version = ParseJobHandler::versionForJob($job))) {
			ParseJobHandler::afterFailure($version, $status, $reason);
		}

		if ($job['type'] === GenerationService::JOB_TYPE) {
			GenerationJobHandler::afterFailure($job, $status, $reason);
		}

		if ($job['type'] === ExportService::JOB_TYPE) {
			ExportJobHandler::afterFailure($job, $status, $reason);
		}
	}
}
