<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Etap 12: prywatne assety (tła i obrazy przypięte do rewizji; adresowane SHA-256 w obrębie projektu, nigdy
 * fizycznie nie usuwane, gdy mogą być użyte w rewizji), ustawienia motywu projektu per typ raportu (dziedziczenie
 * projekt → dokument → plansza) i eksporty PDF ze snapshotem renderu. Wyłącznie addytywnie.
 */
class M0009Themes implements Migration
{
	public function id(): string
	{
		return '0009_themes';
	}

	public function up(\wpdb $wpdb): void
	{
		$charset = $wpdb->get_charset_collate();
		$statements = [];

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('assets') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			kind VARCHAR(20) NOT NULL,
			label VARCHAR(190) NOT NULL DEFAULT '',
			mime VARCHAR(40) NOT NULL,
			bytes BIGINT UNSIGNED NOT NULL,
			width INT UNSIGNED NOT NULL,
			height INT UNSIGNED NOT NULL,
			luma VARCHAR(40) NOT NULL DEFAULT '',
			sha256 CHAR(64) NOT NULL,
			storage_key VARCHAR(190) NOT NULL,
			source_version_uuid CHAR(36) NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			archived_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY project_sha (project_id, sha256),
			KEY project_source (project_id, source_version_uuid)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('project_themes') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT UNSIGNED NOT NULL,
			doc_type VARCHAR(20) NOT NULL,
			settings LONGTEXT NOT NULL,
			lock_version INT UNSIGNED NOT NULL DEFAULT 1,
			updated_by BIGINT UNSIGNED NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY project_type (project_id, doc_type)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('exports') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			document_id BIGINT UNSIGNED NOT NULL,
			revision_id BIGINT UNSIGNED NOT NULL,
			revision_no INT UNSIGNED NOT NULL,
			format VARCHAR(20) NOT NULL DEFAULT 'pdf-16x9',
			status VARCHAR(20) NOT NULL DEFAULT 'queued',
			stage VARCHAR(20) NOT NULL DEFAULT 'queued',
			job_key VARCHAR(64) NOT NULL,
			request_key CHAR(64) NOT NULL,
			snapshot LONGTEXT NOT NULL,
			snapshot_hash CHAR(64) NOT NULL,
			pages INT UNSIGNED NULL,
			bytes BIGINT UNSIGNED NULL,
			sha256 CHAR(64) NULL,
			storage_key VARCHAR(190) NULL,
			renderer VARCHAR(80) NOT NULL DEFAULT '',
			checks LONGTEXT NULL,
			error_code VARCHAR(40) NULL,
			error_message VARCHAR(500) NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			finished_at DATETIME NULL,
			expires_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY project_request (project_id, request_key),
			KEY project_document (project_id, document_id, created_at),
			KEY status_expires (status, expires_at)
		) ENGINE=InnoDB {$charset}";

		foreach ($statements as $sql) {
			if ($wpdb->query($sql) === false) {
				throw new \RuntimeException('Migracja 0009_themes: ' . $wpdb->last_error);
			}
		}
	}
}
