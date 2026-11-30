<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Wspólna baza wiedzy (KNOWLEDGE_SCHEMA.md): wpisy z niemutowalnymi rewizjami, referencje źródeł
 * do fragmentów/notatek, zapisy odłożone przez konflikt, snapshoty, konflikty źródeł,
 * zależności wiedza → sekcja raportu oraz zdarzenia zmian i znaczniki stale. Wyłącznie addytywnie.
 */
class M0003Knowledge implements Migration
{
	public function id(): string
	{
		return '0003_knowledge';
	}

	public function up(\wpdb $wpdb): void
	{
		$charset = $wpdb->get_charset_collate();
		$statements = [];

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('knowledge_items') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			category VARCHAR(30) NOT NULL,
			origin VARCHAR(20) NOT NULL DEFAULT 'manual',
			current_revision_id BIGINT UNSIGNED NULL,
			approved_revision_id BIGINT UNSIGNED NULL,
			revision_count INT UNSIGNED NOT NULL DEFAULT 0,
			lock_version INT UNSIGNED NOT NULL DEFAULT 1,
			created_by BIGINT UNSIGNED NOT NULL,
			updated_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY project_category (project_id, category)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('knowledge_revisions') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			item_id BIGINT UNSIGNED NOT NULL,
			revision_no INT UNSIGNED NOT NULL,
			base_revision_id BIGINT UNSIGNED NULL,
			type VARCHAR(20) NOT NULL,
			category VARCHAR(30) NOT NULL,
			title VARCHAR(190) NOT NULL,
			body LONGTEXT NOT NULL,
			confidence VARCHAR(10) NULL,
			evidence VARCHAR(10) NOT NULL,
			evidence_note VARCHAR(500) NULL,
			change_note VARCHAR(500) NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'review',
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			reviewed_by BIGINT UNSIGNED NULL,
			reviewed_at DATETIME NULL,
			review_note VARCHAR(500) NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY item_revision (item_id, revision_no),
			KEY project_status (project_id, status)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('knowledge_source_refs') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT UNSIGNED NOT NULL,
			revision_id BIGINT UNSIGNED NOT NULL,
			ref_kind VARCHAR(10) NOT NULL,
			source_id BIGINT UNSIGNED NULL,
			source_version_id BIGINT UNSIGNED NULL,
			page INT UNSIGNED NULL,
			fragment_index INT UNSIGNED NULL,
			note_id BIGINT UNSIGNED NULL,
			locator VARCHAR(500) NOT NULL DEFAULT '',
			excerpt TEXT NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY revision_id (revision_id),
			KEY project_source (project_id, source_id),
			KEY note_id (note_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('knowledge_pending_edits') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			item_id BIGINT UNSIGNED NOT NULL,
			base_lock_version INT UNSIGNED NOT NULL,
			base_revision_id BIGINT UNSIGNED NULL,
			payload LONGTEXT NOT NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			resolved_at DATETIME NULL,
			resolved_by BIGINT UNSIGNED NULL,
			resolution VARCHAR(20) NULL,
			resolved_revision_id BIGINT UNSIGNED NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY project_item (project_id, item_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('knowledge_snapshots') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			label VARCHAR(190) NOT NULL,
			item_count INT UNSIGNED NOT NULL,
			checksum CHAR(64) NOT NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY project_created (project_id, created_at)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('knowledge_snapshot_items') . " (
			snapshot_id BIGINT UNSIGNED NOT NULL,
			item_id BIGINT UNSIGNED NOT NULL,
			revision_id BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY (snapshot_id, item_id),
			KEY revision_id (revision_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('knowledge_conflicts') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			item_a_id BIGINT UNSIGNED NOT NULL,
			item_b_id BIGINT UNSIGNED NOT NULL,
			revision_a_id BIGINT UNSIGNED NOT NULL,
			revision_b_id BIGINT UNSIGNED NOT NULL,
			description VARCHAR(1000) NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'open',
			resolution VARCHAR(20) NULL,
			resolution_note VARCHAR(1000) NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			resolved_by BIGINT UNSIGNED NULL,
			resolved_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY project_status (project_id, status),
			KEY item_a (item_a_id),
			KEY item_b (item_b_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('knowledge_dependencies') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT UNSIGNED NOT NULL,
			item_id BIGINT UNSIGNED NOT NULL,
			target_type VARCHAR(40) NOT NULL,
			target_id VARCHAR(64) NOT NULL,
			document_type VARCHAR(20) NOT NULL,
			based_on_revision_id BIGINT UNSIGNED NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY item_target (item_id, target_type, target_id),
			KEY project_target (project_id, target_type, target_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('knowledge_change_events') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			item_id BIGINT UNSIGNED NOT NULL,
			kind VARCHAR(20) NOT NULL,
			from_revision_id BIGINT UNSIGNED NULL,
			to_revision_id BIGINT UNSIGNED NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY project_item (project_id, item_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('stale_marks') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT UNSIGNED NOT NULL,
			target_type VARCHAR(40) NOT NULL,
			target_id VARCHAR(64) NOT NULL,
			document_type VARCHAR(20) NOT NULL,
			item_id BIGINT UNSIGNED NOT NULL,
			event_id BIGINT UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'open',
			created_at DATETIME NOT NULL,
			acknowledged_by BIGINT UNSIGNED NULL,
			acknowledged_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY event_target (event_id, target_type, target_id),
			KEY project_target_status (project_id, target_type, target_id, status)
		) ENGINE=InnoDB {$charset}";

		foreach ($statements as $sql) {
			if ($wpdb->query($sql) === false) {
				throw new \RuntimeException('Migracja 0003 nie powiodła się: ' . $wpdb->last_error);
			}
		}
	}
}
