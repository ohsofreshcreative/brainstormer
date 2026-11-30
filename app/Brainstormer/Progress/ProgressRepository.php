<?php

namespace App\Brainstormer\Progress;

use App\Brainstormer\Support\Tables;

/**
 * Trwały stan postępu (tabela stage_progress) i historia importów raportów.
 */
class ProgressRepository
{
	/** @return array<int, array<string, mixed>> */
	public static function all(): array
	{
		global $wpdb;

		$rows = $wpdb->get_results('SELECT * FROM ' . Tables::name('stage_progress') . ' ORDER BY position', ARRAY_A) ?: [];

		return array_map(function (array $row) {
			foreach (['criteria', 'tests', 'blockers', 'validation_errors'] as $key) {
				$row[$key] = json_decode((string) $row[$key], true) ?: [];
			}

			// $wpdb->prepare() zapisuje null jako pusty ciąg — przywracamy null.
			foreach (['report_status', 'live_status', 'report_file', 'report_sha256'] as $key) {
				$row[$key] = ($row[$key] ?? '') === '' ? null : $row[$key];
			}

			$row['depends_on'] = $row['depends_on'] === '' ? [] : explode(',', $row['depends_on']);

			return $row;
		}, $rows);
	}

	/**
	 * Zapisuje ocenione raporty. Wymaga wcześniejszej autoryzacji wywołującego.
	 *
	 * @param array<string, array<string, mixed>> $states
	 * @return array{ok: int, invalid: int, pending: int}
	 */
	public static function import(array $states, int $userId): array
	{
		global $wpdb;

		$now = current_time('mysql', true);
		$counts = ['ok' => 0, 'invalid' => 0, 'pending' => 0];

		$wpdb->query('START TRANSACTION');

		try {
			foreach ($states as $id => $state) {
				$updated = $wpdb->query($wpdb->prepare(
					'UPDATE ' . Tables::name('stage_progress') . ' SET status = %s, report_status = %s, live_status = %s,
					report_file = %s, report_sha256 = %s, summary = %s, criteria = %s, tests = %s, blockers = %s,
					validation_errors = %s, imported_at = %s, imported_by = %d, row_version = row_version + 1
					WHERE stage_id = %s',
					$state['status'],
					$state['report_status'],
					$state['live_status'],
					$state['report_file'],
					$state['report_sha256'],
					$state['summary'],
					wp_json_encode($state['criteria']),
					wp_json_encode($state['tests']),
					wp_json_encode($state['blockers']),
					wp_json_encode($state['validation_errors']),
					$now,
					$userId,
					$id
				));

				if ($updated === false) {
					throw new \RuntimeException('Zapis postępu nie powiódł się.');
				}

				$result = $state['status'] === 'pending' ? 'pending' : ($state['status'] === 'invalid' ? 'invalid' : 'ok');
				$counts[$result]++;

				$wpdb->insert(Tables::name('stage_report_imports'), [
					'stage_id' => $id,
					'report_sha256' => $state['report_sha256'],
					'result' => $result,
					'errors' => $state['validation_errors'] ? wp_json_encode($state['validation_errors']) : null,
					'imported_by' => $userId,
					'imported_at' => $now,
				]);
			}

			$wpdb->insert(Tables::name('activity_events'), [
				'project_id' => null,
				'user_id' => $userId,
				'action' => 'progress.import',
				'object_type' => 'stage_progress',
				'object_id' => null,
				'meta' => wp_json_encode($counts),
				'created_at' => $now,
			]);

			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');

			throw $e;
		}

		return $counts;
	}

	public static function lastImport(): ?array
	{
		global $wpdb;

		$row = $wpdb->get_row(
			'SELECT user_id, meta, created_at FROM ' . Tables::name('activity_events') . " WHERE action = 'progress.import' ORDER BY id DESC LIMIT 1",
			ARRAY_A
		);

		return $row ?: null;
	}
}
