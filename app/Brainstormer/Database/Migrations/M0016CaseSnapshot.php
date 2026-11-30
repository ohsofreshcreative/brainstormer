<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/** Realizacje: automatyczny zrzut strony (osobno od wgranego obrazu, który ma pierwszeństwo). Wyłącznie addytywnie. */
class M0016CaseSnapshot implements Migration
{
	public function id(): string
	{
		return '0016_case_snapshot';
	}

	public function up(\wpdb $wpdb): void
	{
		$t = Tables::name('cases');
		$have = $wpdb->get_col("SHOW COLUMNS FROM {$t}", 0);
		$add = [];

		if (! in_array('snapshot_id', $have, true)) {
			$add[] = 'ADD COLUMN snapshot_id BIGINT UNSIGNED NULL';
		}

		if (! in_array('snapshot_url', $have, true)) {
			$add[] = "ADD COLUMN snapshot_url VARCHAR(500) NOT NULL DEFAULT ''";
		}

		if ($add && $wpdb->query("ALTER TABLE {$t} " . implode(', ', $add)) === false) {
			throw new \RuntimeException('Migracja 0016: ' . $wpdb->last_error);
		}
	}
}
