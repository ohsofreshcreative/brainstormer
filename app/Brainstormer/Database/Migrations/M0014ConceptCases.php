<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Warsztat koncepcyjny (przed umową) na silniku Discovery: rodzaj sesji `kind` (discovery|concept).
 * Biblioteka realizacji agencji (wspólna dla projektów), dopasowywana do branży i obszaru potrzeby.
 * Wyłącznie addytywnie; idempotentnie.
 */
class M0014ConceptCases implements Migration
{
	public function id(): string
	{
		return '0014_concept_cases';
	}

	public function up(\wpdb $wpdb): void
	{
		$sessions = Tables::name('discovery_sessions');

		if (! in_array('kind', $wpdb->get_col("SHOW COLUMNS FROM {$sessions}", 0), true)
			&& $wpdb->query("ALTER TABLE {$sessions} ADD COLUMN kind VARCHAR(20) NOT NULL DEFAULT 'discovery' AFTER project_id, ADD KEY project_kind (project_id, kind)") === false) {
			throw new \RuntimeException('Migracja 0014 (kind): ' . $wpdb->last_error);
		}

		$sql = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('cases') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			title VARCHAR(190) NOT NULL,
			industry VARCHAR(190) NOT NULL DEFAULT '',
			need VARCHAR(30) NOT NULL DEFAULT 'image',
			summary TEXT NULL,
			metric_value VARCHAR(40) NOT NULL DEFAULT '',
			metric_label VARCHAR(190) NOT NULL DEFAULT '',
			company_gain TEXT NULL,
			client_gain TEXT NULL,
			show_on_screen TEXT NULL,
			url VARCHAR(500) NOT NULL DEFAULT '',
			image_id BIGINT UNSIGNED NULL,
			status VARCHAR(10) NOT NULL DEFAULT 'active',
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY need_status (status, need)
		) ENGINE=InnoDB " . $wpdb->get_charset_collate();

		if ($wpdb->query($sql) === false) {
			throw new \RuntimeException('Migracja 0014 (cases): ' . $wpdb->last_error);
		}
	}
}
