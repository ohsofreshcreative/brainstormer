<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Discovery Studio (DISCOVERY_SCHEMA.md): sesje warsztatu, sekcje, pytania ze stabilnym UUID i historią wersji,
 * odpowiedzi jako niemutowalne wersje (stan answered/unknown/not_applicable/empty, autor, źródło) oraz
 * snapshoty eksportu (zatwierdzony zestaw, wybrany zakres, SHA-256). Wyłącznie addytywnie.
 */
class M0005Discovery implements Migration
{
	public function id(): string
	{
		return '0005_discovery';
	}

	public function up(\wpdb $wpdb): void
	{
		$charset = $wpdb->get_charset_collate();
		$statements = [];

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('discovery_sessions') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(190) NOT NULL,
			goal TEXT NULL,
			scope TEXT NULL,
			agenda TEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			set_version INT UNSIGNED NOT NULL DEFAULT 1,
			approved_set_version INT UNSIGNED NULL,
			approved_by BIGINT UNSIGNED NULL,
			approved_at DATETIME NULL,
			lock_version INT UNSIGNED NOT NULL DEFAULT 1,
			source_session_id BIGINT UNSIGNED NULL,
			copied_answers TINYINT(1) NOT NULL DEFAULT 0,
			created_by BIGINT UNSIGNED NOT NULL,
			updated_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			deleted_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY project_status (project_id, status),
			KEY project_updated (project_id, updated_at)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('discovery_sections') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			session_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(190) NOT NULL,
			position INT UNSIGNED NOT NULL,
			source_section_id BIGINT UNSIGNED NULL,
			created_at DATETIME NOT NULL,
			deleted_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY session_position (session_id, position),
			KEY project_id (project_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('discovery_questions') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			session_id BIGINT UNSIGNED NOT NULL,
			section_id BIGINT UNSIGNED NULL,
			position INT UNSIGNED NOT NULL,
			category VARCHAR(30) NOT NULL,
			text TEXT NOT NULL,
			help TEXT NULL,
			origin VARCHAR(20) NOT NULL DEFAULT 'manual',
			proposal_id BIGINT UNSIGNED NULL,
			selected TINYINT(1) NOT NULL DEFAULT 1,
			version INT UNSIGNED NOT NULL DEFAULT 1,
			lock_version INT UNSIGNED NOT NULL DEFAULT 1,
			source_question_id BIGINT UNSIGNED NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			created_by BIGINT UNSIGNED NOT NULL,
			updated_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY session_order (session_id, status, section_id, position),
			KEY project_category (project_id, category)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('discovery_question_versions') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT UNSIGNED NOT NULL,
			question_id BIGINT UNSIGNED NOT NULL,
			version_no INT UNSIGNED NOT NULL,
			category VARCHAR(30) NOT NULL,
			text TEXT NOT NULL,
			help TEXT NULL,
			change_note VARCHAR(255) NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY question_version (question_id, version_no),
			KEY project_id (project_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('discovery_answers') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			session_id BIGINT UNSIGNED NOT NULL,
			question_id BIGINT UNSIGNED NOT NULL,
			version_no INT UNSIGNED NOT NULL,
			question_version INT UNSIGNED NOT NULL,
			state VARCHAR(20) NOT NULL,
			text TEXT NULL,
			source VARCHAR(20) NOT NULL,
			source_note VARCHAR(255) NULL,
			copied_from_answer_id BIGINT UNSIGNED NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY question_version (question_id, version_no),
			KEY session_question (session_id, question_id),
			KEY project_id (project_id)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('discovery_exports') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			session_id BIGINT UNSIGNED NOT NULL,
			version_no INT UNSIGNED NOT NULL,
			set_version INT UNSIGNED NOT NULL,
			scope LONGTEXT NOT NULL,
			payload LONGTEXT NOT NULL,
			sha256 CHAR(64) NOT NULL,
			question_count INT UNSIGNED NOT NULL DEFAULT 0,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY session_version (session_id, version_no),
			KEY project_id (project_id)
		) ENGINE=InnoDB {$charset}";

		foreach ($statements as $sql) {
			if ($wpdb->query($sql) === false) {
				throw new \RuntimeException('Migracja 0005_discovery: ' . $wpdb->last_error);
			}
		}
	}
}
