<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Etap 13: indeksy pod stronicowane listy (sortowanie po dacie zmiany zamiast filesort na pełnej tabeli).
 * Wyłącznie addytywnie; idempotentnie (pomija istniejące klucze).
 */
class M0010ListIndexes implements Migration
{
	public function id(): string
	{
		return '0010_list_indexes';
	}

	public function up(\wpdb $wpdb): void
	{
		$keys = [
			Tables::name('projects') => ['status_updated' => '(status, updated_at, id)'],
			Tables::name('sources') => ['project_status_updated' => '(project_id, status, updated_at, id)'],
		];

		foreach ($keys as $table => $wanted) {
			$existing = $wpdb->get_col("SHOW INDEX FROM {$table}", 2);

			foreach ($wanted as $name => $columns) {
				if (in_array($name, $existing, true)) {
					continue;
				}

				if ($wpdb->query("ALTER TABLE {$table} ADD KEY {$name} {$columns}") === false) {
					throw new \RuntimeException("Migracja 0010: nie udało się dodać indeksu {$name}: " . $wpdb->last_error);
				}
			}
		}
	}
}
