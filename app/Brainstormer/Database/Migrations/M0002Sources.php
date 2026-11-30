<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Projekty (firma/branża/brief), notatki, materiały z wersjami i fragmentami tekstu,
 * referencje użycia źródeł oraz trwała kolejka jobów (ADR-001 §5). Wyłącznie addytywnie.
 */
class M0002Sources implements Migration
{
	public function id(): string
	{
		return '0002_sources';
	}

	public function up(\wpdb $wpdb): void
	{
		$charset = $wpdb->get_charset_collate();
		$projects = Tables::name('projects');

		$columns = $wpdb->get_col("SHOW COLUMNS FROM {$projects}");
		$add = [
			'company' => "ADD COLUMN company VARCHAR(190) NOT NULL DEFAULT '' AFTER name",
			'industry' => "ADD COLUMN industry VARCHAR(120) NOT NULL DEFAULT '' AFTER company",
			'brief' => 'ADD COLUMN brief LONGTEXT NULL AFTER industry',
			'updated_by' => 'ADD COLUMN updated_by BIGINT UNSIGNED NULL AFTER created_by',
		];
		$alter = array_values(array_diff_key($add, array_flip($columns)));

		$statements = [];

		if ($alter) {
			$statements[] = "ALTER TABLE {$projects} " . implode(', ', $alter);
		}

		$indexes = $wpdb->get_col("SHOW INDEX FROM {$projects}", 2);

		if (! in_array('industry', $indexes, true)) {
			$statements[] = "ALTER TABLE {$projects} ADD KEY industry (industry)";
		}

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('project_notes') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(190) NOT NULL,
			body LONGTEXT NOT NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			updated_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			lock_version INT UNSIGNED NOT NULL DEFAULT 1,
			deleted_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY project_updated (project_id, updated_at)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('sources') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(190) NOT NULL,
			kind VARCHAR(20) NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			current_version_id BIGINT UNSIGNED NULL,
			ai_allowed TINYINT UNSIGNED NOT NULL DEFAULT 0,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			deleted_at DATETIME NULL,
			deleted_by BIGINT UNSIGNED NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY project_status (project_id, status)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('source_versions') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			source_id BIGINT UNSIGNED NOT NULL,
			version_no INT UNSIGNED NOT NULL,
			original_name VARCHAR(190) NOT NULL,
			extension VARCHAR(10) NOT NULL,
			mime VARCHAR(100) NOT NULL,
			size_bytes BIGINT UNSIGNED NOT NULL,
			sha256 CHAR(64) NOT NULL,
			storage_key VARCHAR(120) NOT NULL,
			parse_status VARCHAR(20) NOT NULL DEFAULT 'pending',
			parse_detail LONGTEXT NULL,
			page_count INT UNSIGNED NULL,
			width INT UNSIGNED NULL,
			height INT UNSIGNED NULL,
			parsed_at DATETIME NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			purged_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY source_version (source_id, version_no),
			KEY project_parse (project_id, parse_status)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('source_chunks') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT UNSIGNED NOT NULL,
			source_version_id BIGINT UNSIGNED NOT NULL,
			page INT UNSIGNED NOT NULL DEFAULT 0,
			fragment_index INT UNSIGNED NOT NULL,
			locator VARCHAR(500) NOT NULL,
			text MEDIUMTEXT NOT NULL,
			char_count INT UNSIGNED NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY version_location (source_version_id, page, fragment_index),
			KEY project_id (project_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('source_references') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT UNSIGNED NOT NULL,
			source_id BIGINT UNSIGNED NOT NULL,
			source_version_id BIGINT UNSIGNED NULL,
			ref_type VARCHAR(40) NOT NULL,
			ref_id VARCHAR(64) NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY source_id (source_id),
			KEY project_id (project_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('jobs') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			type VARCHAR(40) NOT NULL,
			idempotency_key VARCHAR(120) NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'queued',
			attempts INT UNSIGNED NOT NULL DEFAULT 0,
			max_attempts INT UNSIGNED NOT NULL DEFAULT 3,
			available_at DATETIME NOT NULL,
			lease_until DATETIME NULL,
			heartbeat_at DATETIME NULL,
			started_at DATETIME NULL,
			finished_at DATETIME NULL,
			payload TEXT NOT NULL,
			result_ref VARCHAR(120) NULL,
			error_code VARCHAR(40) NULL,
			error_message VARCHAR(500) NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY project_idempotency (project_id, idempotency_key),
			KEY status_available (status, available_at),
			KEY project_status (project_id, status)
		) ENGINE=InnoDB {$charset}";

		foreach ($statements as $sql) {
			if ($wpdb->query($sql) === false) {
				throw new \RuntimeException('Migracja 0002 nie powiodła się: ' . $wpdb->last_error);
			}
		}
	}
}
