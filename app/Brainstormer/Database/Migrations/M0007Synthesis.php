<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Synteza Discovery (etap 08): przebiegi syntezy i propozycje wiedzy z odpowiedzi, referencje wiedzy do odpowiedzi
 * i pytań Discovery oraz snapshot „do strategii” (lista braków i sprzeczności przypięta do snapshotu).
 * Wyłącznie addytywnie.
 */
class M0007Synthesis implements Migration
{
	public function id(): string
	{
		return '0007_synthesis';
	}

	public function up(\wpdb $wpdb): void
	{
		$charset = $wpdb->get_charset_collate();
		$statements = [];

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('synthesis_runs') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			request_key CHAR(64) NOT NULL,
			scope LONGTEXT NOT NULL,
			input_hash CHAR(64) NOT NULL,
			summary LONGTEXT NOT NULL,
			proposal_count INT UNSIGNED NOT NULL DEFAULT 0,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY project_request (project_id, request_key),
			KEY project_created (project_id, created_at)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('synthesis_proposals') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			run_id BIGINT UNSIGNED NOT NULL,
			position INT UNSIGNED NOT NULL,
			kind VARCHAR(20) NOT NULL,
			source_key VARCHAR(80) NOT NULL,
			input_ref VARCHAR(80) NOT NULL,
			type VARCHAR(20) NOT NULL,
			category VARCHAR(30) NOT NULL,
			title VARCHAR(190) NOT NULL,
			body TEXT NOT NULL,
			refs LONGTEXT NOT NULL,
			flags LONGTEXT NOT NULL,
			original LONGTEXT NOT NULL,
			target_item_id BIGINT UNSIGNED NULL,
			base_revision_id BIGINT UNSIGNED NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			version INT UNSIGNED NOT NULL DEFAULT 1,
			edited TINYINT(1) NOT NULL DEFAULT 0,
			claim_token CHAR(36) NULL,
			claimed_at DATETIME NULL,
			result_item_id BIGINT UNSIGNED NULL,
			result_revision_id BIGINT UNSIGNED NULL,
			result_approved TINYINT(1) NOT NULL DEFAULT 0,
			decision_note VARCHAR(500) NULL,
			decided_by BIGINT UNSIGNED NULL,
			decided_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY run_position (run_id, position),
			KEY project_source (project_id, source_key, status),
			KEY run_status (run_id, status)
		) ENGINE=InnoDB {$charset}";

		foreach ($statements as $sql) {
			if ($wpdb->query($sql) === false) {
				throw new \RuntimeException('Migracja 0007_synthesis: ' . $wpdb->last_error);
			}
		}

		$columns = [
			[Tables::name('knowledge_source_refs'), 'answer_id', 'BIGINT UNSIGNED NULL AFTER note_id'],
			[Tables::name('knowledge_source_refs'), 'question_id', 'BIGINT UNSIGNED NULL AFTER answer_id'],
			[Tables::name('knowledge_snapshots'), 'purpose', "VARCHAR(20) NOT NULL DEFAULT 'general' AFTER label"],
			[Tables::name('knowledge_snapshots'), 'synthesis_run_id', 'BIGINT UNSIGNED NULL AFTER purpose'],
			[Tables::name('knowledge_snapshots'), 'extras', 'LONGTEXT NULL AFTER checksum'],
			[Tables::name('knowledge_snapshots'), 'extras_hash', 'CHAR(64) NULL AFTER extras'],
		];

		foreach ($columns as [$table, $column, $definition]) {
			if (! $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s", $column))) {
				if ($wpdb->query("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}") === false) {
					throw new \RuntimeException('Migracja 0007_synthesis: ' . $wpdb->last_error);
				}
			}
		}
	}
}
