<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Dokumenty strategii (etap 09: UX): dokument z przypiętym snapshotem wiedzy, szablonem i wersją schematu
 * Page/Block oraz niemutowalne rewizje treści (pełny JSON dokumentu + SHA-256). Wyłącznie addytywnie.
 */
class M0008Strategy implements Migration
{
	public function id(): string
	{
		return '0008_strategy';
	}

	public function up(\wpdb $wpdb): void
	{
		$charset = $wpdb->get_charset_collate();
		$statements = [];

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('strategy_documents') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			type VARCHAR(20) NOT NULL,
			title VARCHAR(190) NOT NULL,
			template_id VARCHAR(40) NOT NULL,
			template_version INT UNSIGNED NOT NULL,
			schema_version VARCHAR(40) NOT NULL,
			knowledge_snapshot_id BIGINT UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			lock_version INT UNSIGNED NOT NULL DEFAULT 1,
			current_revision_id BIGINT UNSIGNED NULL,
			request_key CHAR(64) NOT NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			updated_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY project_request (project_id, request_key),
			KEY project_type (project_id, type)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('document_revisions') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			document_id BIGINT UNSIGNED NOT NULL,
			revision_no INT UNSIGNED NOT NULL,
			base_revision_id BIGINT UNSIGNED NULL,
			snapshot_id BIGINT UNSIGNED NULL,
			origin VARCHAR(20) NOT NULL,
			change_note VARCHAR(500) NOT NULL DEFAULT '',
			sections_changed VARCHAR(500) NOT NULL DEFAULT '',
			content LONGTEXT NOT NULL,
			content_hash CHAR(64) NOT NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY document_revision (document_id, revision_no),
			KEY project_document (project_id, document_id)
		) ENGINE=InnoDB {$charset}";

		foreach ($statements as $sql) {
			if ($wpdb->query($sql) === false) {
				throw new \RuntimeException('Migracja 0008_strategy: ' . $wpdb->last_error);
			}
		}
	}
}
