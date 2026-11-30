<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Fundament: projekty, członkostwo, postęp etapów, historia importu raportów, rejestr audytu.
 */
class M0001Foundation implements Migration
{
	public function id(): string
	{
		return '0001_foundation';
	}

	public function up(\wpdb $wpdb): void
	{
		$charset = $wpdb->get_charset_collate();

		$statements = [
			'CREATE TABLE IF NOT EXISTS ' . Tables::name('projects') . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL,
				name VARCHAR(190) NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				created_by BIGINT UNSIGNED NOT NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				lock_version INT UNSIGNED NOT NULL DEFAULT 1,
				PRIMARY KEY (id),
				UNIQUE KEY uuid (uuid),
				KEY status (status)
			) ENGINE=InnoDB {$charset}",

			'CREATE TABLE IF NOT EXISTS ' . Tables::name('project_members') . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				project_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				role VARCHAR(20) NOT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY project_user (project_id, user_id),
				KEY user_id (user_id)
			) ENGINE=InnoDB {$charset}",

			'CREATE TABLE IF NOT EXISTS ' . Tables::name('stage_progress') . " (
				stage_id CHAR(2) NOT NULL,
				title VARCHAR(190) NOT NULL,
				position TINYINT UNSIGNED NOT NULL,
				depends_on VARCHAR(64) NOT NULL DEFAULT '',
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				report_status VARCHAR(20) NULL,
				live_status VARCHAR(20) NULL,
				report_file VARCHAR(190) NULL,
				report_sha256 CHAR(64) NULL,
				summary TEXT NULL,
				criteria LONGTEXT NULL,
				tests LONGTEXT NULL,
				blockers LONGTEXT NULL,
				validation_errors LONGTEXT NULL,
				imported_at DATETIME NULL,
				imported_by BIGINT UNSIGNED NULL,
				row_version INT UNSIGNED NOT NULL DEFAULT 1,
				PRIMARY KEY (stage_id),
				KEY position (position),
				KEY status (status)
			) ENGINE=InnoDB {$charset}",

			'CREATE TABLE IF NOT EXISTS ' . Tables::name('stage_report_imports') . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				stage_id CHAR(2) NOT NULL,
				report_sha256 CHAR(64) NULL,
				result VARCHAR(20) NOT NULL,
				errors TEXT NULL,
				imported_by BIGINT UNSIGNED NOT NULL,
				imported_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY stage_imported (stage_id, imported_at)
			) ENGINE=InnoDB {$charset}",

			'CREATE TABLE IF NOT EXISTS ' . Tables::name('activity_events') . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				project_id BIGINT UNSIGNED NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				action VARCHAR(64) NOT NULL,
				object_type VARCHAR(40) NOT NULL,
				object_id VARCHAR(64) NULL,
				meta TEXT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY project_created (project_id, created_at),
				KEY action (action)
			) ENGINE=InnoDB {$charset}",
		];

		foreach ($statements as $sql) {
			if ($wpdb->query($sql) === false) {
				throw new \RuntimeException('Migracja 0001 nie powiodła się: ' . $wpdb->last_error);
			}
		}
	}
}
