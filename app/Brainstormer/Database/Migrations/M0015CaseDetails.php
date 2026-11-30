<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/** Realizacje: wyzwanie, zakres prac, rok i argument do rozmowy (tylko dla handlowca). Wyłącznie addytywnie. */
class M0015CaseDetails implements Migration
{
	public function id(): string
	{
		return '0015_case_details';
	}

	public function up(\wpdb $wpdb): void
	{
		$t = Tables::name('cases');
		$have = $wpdb->get_col("SHOW COLUMNS FROM {$t}", 0);
		$add = [];

		foreach (['challenge' => 'TEXT NULL', 'scope' => "VARCHAR(500) NOT NULL DEFAULT ''", 'year' => "VARCHAR(10) NOT NULL DEFAULT ''", 'argument' => 'TEXT NULL'] as $col => $def) {
			if (! in_array($col, $have, true)) {
				$add[] = "ADD COLUMN {$col} {$def}";
			}
		}

		if ($add && $wpdb->query("ALTER TABLE {$t} " . implode(', ', $add)) === false) {
			throw new \RuntimeException('Migracja 0015: ' . $wpdb->last_error);
		}
	}
}
