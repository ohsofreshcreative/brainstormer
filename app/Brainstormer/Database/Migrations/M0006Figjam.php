<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Wymiana Discovery ↔ FigJam (FIGJAM_CONNECTOR.md): powiązanie sesji z boardem (file_key), trwała mapa
 * UUID pytań/odpowiedzi ↔ node ID oraz batche eksportu/importu z idempotencją po batch_id i SHA-256.
 * Odpowiedzi z importu wskazują batch. Wyłącznie addytywnie.
 */
class M0006Figjam implements Migration
{
	public function id(): string
	{
		return '0006_figjam';
	}

	public function up(\wpdb $wpdb): void
	{
		$charset = $wpdb->get_charset_collate();
		$statements = [];

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('figjam_bindings') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			session_id BIGINT UNSIGNED NOT NULL,
			file_key VARCHAR(64) NOT NULL,
			page_id VARCHAR(64) NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY session_file (session_id, file_key),
			KEY project_id (project_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('figjam_node_map') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT UNSIGNED NOT NULL,
			binding_id BIGINT UNSIGNED NOT NULL,
			kind VARCHAR(10) NOT NULL,
			object_uuid CHAR(36) NOT NULL,
			node_id VARCHAR(64) NOT NULL,
			status VARCHAR(10) NOT NULL DEFAULT 'active',
			first_batch_id BIGINT UNSIGNED NOT NULL,
			last_batch_id BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY binding_node (binding_id, node_id),
			UNIQUE KEY binding_object (binding_id, kind, object_uuid),
			KEY project_id (project_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('figjam_batches') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			session_id BIGINT UNSIGNED NOT NULL,
			binding_id BIGINT UNSIGNED NULL,
			direction VARCHAR(10) NOT NULL,
			status VARCHAR(12) NOT NULL,
			set_version INT UNSIGNED NOT NULL,
			sha256 CHAR(64) NOT NULL,
			payload LONGTEXT NOT NULL,
			plan LONGTEXT NULL,
			plan_hash CHAR(64) NULL,
			summary TEXT NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			applied_by BIGINT UNSIGNED NULL,
			applied_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY session_batch (session_id, direction, uuid),
			KEY project_created (project_id, created_at)
		) ENGINE=InnoDB {$charset}";

		foreach ($statements as $sql) {
			if ($wpdb->query($sql) === false) {
				throw new \RuntimeException('Migracja 0006_figjam: ' . $wpdb->last_error);
			}
		}

		$answers = Tables::name('discovery_answers');

		if (! $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$answers} LIKE %s", 'import_batch_id'))) {
			if ($wpdb->query("ALTER TABLE {$answers} ADD COLUMN import_batch_id BIGINT UNSIGNED NULL AFTER copied_from_answer_id") === false) {
				throw new \RuntimeException('Migracja 0006_figjam: ' . $wpdb->last_error);
			}
		}
	}
}
