<?php

namespace App\Brainstormer\Progress;

use App\Brainstormer\Support\Config;

/**
 * Dane panelu Postęp (widok i REST) — tylko z trwałego stanu + kontrola aktualności pliku.
 * Bez procentów: status pochodzi wyłącznie z zaimportowanego raportu.
 */
class ProgressView
{
	public const LABELS = [
		'pending' => ['Oczekuje — brak raportu', '○'],
		'running' => ['W toku', '◐'],
		'done' => ['Ukończony', '✓'],
		'blocked' => ['Zablokowany', '■'],
		'failed' => ['Niepowodzenie', '✕'],
		'interrupted' => ['Przerwany', '‖'],
		'invalid' => ['Raport niepoprawny', '⚠'],
	];

	/** @return array<int, array<string, mixed>> */
	public static function stages(): array
	{
		$rows = ProgressRepository::all();
		$statusById = array_column($rows, 'status', 'stage_id');
		$definitions = Stages::all();
		$dir = Config::reportsDir();

		return array_map(function (array $row) use ($statusById, $definitions, $dir) {
			$current = ReportReader::fileHash($dir, $row['stage_id']);
			[$label, $icon] = self::LABELS[$row['status']] ?? self::LABELS['invalid'];

			return [
				'id' => $row['stage_id'],
				'title' => $row['title'],
				'status' => $row['status'],
				'status_label' => $label,
				'status_icon' => $icon,
				'report_status' => $row['report_status'],
				'live_status' => $row['live_status'],
				'report_file' => $row['report_file'],
				'summary' => $row['summary'],
				'depends_on' => array_map(fn ($dep) => [
					'id' => $dep,
					'satisfied' => ($statusById[$dep] ?? null) === 'done',
				], $row['depends_on']),
				'deps_source' => $definitions[$row['stage_id']]['deps_source'] ?? 'assumed',
				'criteria' => $row['criteria'],
				'criteria_counts' => self::counts($row['criteria']),
				'tests' => $row['tests'],
				'tests_counts' => self::counts($row['tests']),
				'blockers' => $row['blockers'],
				'validation_errors' => $row['validation_errors'],
				'imported_at' => $row['imported_at'],
				'stale' => $current !== $row['report_sha256'],
				'row_version' => (int) $row['row_version'],
			];
		}, $rows);
	}

	private static function counts(array $items): array
	{
		$counts = ['PASS' => 0, 'FAIL' => 0, 'NOT_RUN' => 0];

		foreach ($items as $item) {
			$counts[$item['status']] = ($counts[$item['status']] ?? 0) + 1;
		}

		return $counts;
	}
}
