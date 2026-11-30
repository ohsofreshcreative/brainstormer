<?php

namespace App\Brainstormer\Jobs;

use App\Brainstormer\Support\Tables;

/**
 * Trwała kolejka jobów (ADR-001 §5). Status wyłącznie z bazy: queued/running/succeeded/failed/cancelled.
 * Idempotencja: UNIQUE(project_id, idempotency_key) — ponowne zlecenie zwraca istniejący job.
 * Claim warunkowym UPDATE; wygasły lease (crash/restart) wraca do kolejki albo kończy się failed.
 */
class JobQueue
{
	public const LEASE_SECONDS = 120;

	public static function enqueue(int $projectId, string $type, string $key, array $payload, int $userId, int $maxAttempts = 3): array
	{
		global $wpdb;

		$now = self::now();
		$wpdb->query($wpdb->prepare(
			'INSERT IGNORE INTO ' . Tables::name('jobs') . ' (uuid, project_id, type, idempotency_key, status, attempts, max_attempts, available_at, payload, created_by, created_at, updated_at)
			VALUES (%s, %d, %s, %s, %s, 0, %d, %s, %s, %d, %s, %s)',
			wp_generate_uuid4(), $projectId, $type, $key, 'queued', $maxAttempts, $now, wp_json_encode($payload), $userId, $now, $now
		));

		return self::findByKey($projectId, $key);
	}

	/** Ponowienie zakończonego joba: ten sam wiersz wraca do kolejki (brak duplikatu). */
	public static function retry(int $projectId, string $key): ?array
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('jobs') . " SET status = 'queued', attempts = 0, available_at = %s, lease_until = NULL, error_code = NULL, error_message = NULL, finished_at = NULL, updated_at = %s
			WHERE project_id = %d AND idempotency_key = %s AND status IN ('failed', 'cancelled', 'succeeded')",
			self::now(), self::now(), $projectId, $key
		));

		return self::findByKey($projectId, $key);
	}

	public static function findByKey(int $projectId, string $key): ?array
	{
		global $wpdb;

		return $wpdb->get_row($wpdb->prepare(
			'SELECT * FROM ' . Tables::name('jobs') . ' WHERE project_id = %d AND idempotency_key = %s',
			$projectId,
			$key
		), ARRAY_A) ?: null;
	}

	public static function find(int $id): ?array
	{
		global $wpdb;

		return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('jobs') . ' WHERE id = %d', $id), ARRAY_A) ?: null;
	}

	/**
	 * Przejmuje jeden job gotowy do wykonania. Jeden działający job danego typu na projekt.
	 */
	public static function claim(?array $types = null, ?int $projectId = null): ?array
	{
		global $wpdb;

		self::recoverOrphans();

		$table = Tables::name('jobs');
		$now = self::now();
		$typeSql = '';

		if ($types) {
			$typeSql = ' AND type IN (' . implode(',', array_map(fn ($t) => $wpdb->prepare('%s', $t), $types)) . ')';
		}

		if ($projectId !== null) {
			$typeSql .= $wpdb->prepare(' AND project_id = %d', $projectId);
		}

		$candidates = $wpdb->get_results($wpdb->prepare(
			"SELECT id, project_id, type FROM {$table} WHERE status = 'queued' AND available_at <= %s{$typeSql} ORDER BY available_at, id LIMIT 20",
			$now
		), ARRAY_A) ?: [];

		foreach ($candidates as $candidate) {
			$busy = (int) $wpdb->get_var($wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE project_id = %d AND type = %s AND status = 'running' AND lease_until > %s",
				$candidate['project_id'], $candidate['type'], $now
			));

			if ($busy > 0) {
				continue;
			}

			$claimed = $wpdb->query($wpdb->prepare(
				"UPDATE {$table} SET status = 'running', attempts = attempts + 1, lease_until = %s, heartbeat_at = %s, started_at = %s, updated_at = %s
				WHERE id = %d AND status = 'queued'",
				self::now(self::LEASE_SECONDS), $now, $now, $now, $candidate['id']
			));

			if ($claimed === 1) {
				return self::find((int) $candidate['id']);
			}
		}

		return null;
	}

	public static function heartbeat(int $id, int $leaseSeconds = self::LEASE_SECONDS): void
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('jobs') . " SET heartbeat_at = %s, lease_until = %s WHERE id = %d AND status = 'running'",
			self::now(), self::now($leaseSeconds), $id
		));
	}

	public static function succeed(int $id, ?string $resultRef = null): void
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('jobs') . " SET status = 'succeeded', result_ref = %s, lease_until = NULL, finished_at = %s, updated_at = %s, error_code = NULL, error_message = NULL
			WHERE id = %d AND status = 'running'",
			$resultRef, self::now(), self::now(), $id
		));
	}

	/**
	 * Błąd wykonania. Retryable i są jeszcze próby → queued z backoffem 30 s × 2^(próba-1) albo z opóźnieniem
	 * wskazanym przez dostawcę (Retry-After, nie krótszym niż backoff); inaczej failed.
	 * @return string nowy status
	 */
	public static function fail(int $id, string $code, string $message, bool $retryable, ?int $minDelay = null): string
	{
		global $wpdb;

		$job = self::find($id);

		if (! $job || $job['status'] !== 'running') {
			return $job['status'] ?? 'missing';
		}

		$retry = $retryable && (int) $job['attempts'] < (int) $job['max_attempts'];
		$status = $retry ? 'queued' : 'failed';
		$delay = max(30 * (2 ** max(0, (int) $job['attempts'] - 1)), (int) $minDelay);

		$finished = $retry ? 'NULL' : $wpdb->prepare('%s', self::now());

		$wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('jobs') . " SET status = %s, error_code = %s, error_message = %s, lease_until = NULL, available_at = %s, finished_at = {$finished}, updated_at = %s
			WHERE id = %d",
			$status, substr($code, 0, 40), mb_substr($message, 0, 500), self::now($retry ? $delay : 0), self::now(), $id
		));

		return $status;
	}

	public static function cancelForKey(int $projectId, string $key): void
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('jobs') . " SET status = 'cancelled', lease_until = NULL, finished_at = %s, updated_at = %s
			WHERE project_id = %d AND idempotency_key = %s AND status IN ('queued', 'running')",
			self::now(), self::now(), $projectId, $key
		));
	}

	/** Joby z wygasłym lease (crash workera, restart) → kolejka z backoffem albo failed po limicie prób. */
	public static function recoverOrphans(): int
	{
		global $wpdb;

		$table = Tables::name('jobs');
		$now = self::now();

		$failed = (int) $wpdb->query($wpdb->prepare(
			"UPDATE {$table} SET status = 'failed', error_code = 'orphaned', error_message = 'Worker przerwał pracę (wygasła blokada); wyczerpano próby.', lease_until = NULL, finished_at = %s, updated_at = %s
			WHERE status = 'running' AND lease_until < %s AND attempts >= max_attempts",
			$now, $now, $now
		));

		$requeued = (int) $wpdb->query($wpdb->prepare(
			"UPDATE {$table} SET status = 'queued', error_code = 'orphaned', error_message = 'Worker przerwał pracę (wygasła blokada); ponowienie.', lease_until = NULL, available_at = %s, updated_at = %s
			WHERE status = 'running' AND lease_until < %s",
			$now, $now, $now
		));

		return $failed + $requeued;
	}

	/** @return array<string, int> liczba jobów wg statusu */
	public static function counts(): array
	{
		global $wpdb;

		$rows = $wpdb->get_results('SELECT status, COUNT(*) AS n FROM ' . Tables::name('jobs') . ' GROUP BY status', ARRAY_A) ?: [];

		return array_column($rows, 'n', 'status');
	}

	public static function now(int $offsetSeconds = 0): string
	{
		return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
	}
}
