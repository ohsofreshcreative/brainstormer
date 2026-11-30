<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Silnik generowania AI (AI_CONTRACT.md): przebiegi generowania z przypiętym kontekstem i checkpointem odpowiedzi,
 * propozycje do przeglądu (nigdy bezpośredni zapis) oraz prywatny log metadanych wywołań (bez treści) służący
 * też do rozliczania budżetu. Wyłącznie addytywnie.
 */
class M0004Ai implements Migration
{
	public function id(): string
	{
		return '0004_ai';
	}

	public function up(\wpdb $wpdb): void
	{
		$charset = $wpdb->get_charset_collate();
		$statements = [];

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('generation_runs') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			request_key CHAR(64) NOT NULL,
			job_key VARCHAR(120) NOT NULL,
			kind VARCHAR(40) NOT NULL,
			mode VARCHAR(10) NOT NULL,
			provider VARCHAR(40) NOT NULL,
			model VARCHAR(120) NOT NULL DEFAULT '',
			prompt_id VARCHAR(60) NOT NULL,
			prompt_version SMALLINT UNSIGNED NOT NULL,
			prompt_hash CHAR(64) NOT NULL,
			schema_version VARCHAR(80) NOT NULL,
			snapshot_id BIGINT UNSIGNED NULL,
			params LONGTEXT NULL,
			context LONGTEXT NOT NULL,
			context_meta LONGTEXT NULL,
			input_hash CHAR(64) NOT NULL,
			fixture_scenario VARCHAR(40) NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'queued',
			checkpoint_response LONGTEXT NULL,
			checkpoint_at DATETIME NULL,
			response_hash CHAR(64) NULL,
			input_tokens INT UNSIGNED NOT NULL DEFAULT 0,
			output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
			cost_micros BIGINT UNSIGNED NOT NULL DEFAULT 0,
			proposal_count INT UNSIGNED NOT NULL DEFAULT 0,
			rejected_count INT UNSIGNED NOT NULL DEFAULT 0,
			error_code VARCHAR(40) NULL,
			error_message VARCHAR(500) NULL,
			created_by BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			finished_at DATETIME NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY project_request (project_id, request_key),
			KEY project_status (project_id, status),
			KEY project_created (project_id, created_at)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('generation_proposals') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			run_id BIGINT UNSIGNED NOT NULL,
			position SMALLINT UNSIGNED NOT NULL,
			kind VARCHAR(40) NOT NULL,
			mode VARCHAR(10) NOT NULL,
			target_type VARCHAR(40) NOT NULL,
			target_id VARCHAR(64) NULL,
			base_revision_id BIGINT UNSIGNED NULL,
			payload LONGTEXT NOT NULL,
			refs LONGTEXT NULL,
			evidence VARCHAR(10) NOT NULL DEFAULT 'none',
			flags VARCHAR(255) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			decided_by BIGINT UNSIGNED NULL,
			decided_at DATETIME NULL,
			decision_note VARCHAR(500) NULL,
			applied_ref VARCHAR(64) NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY run_position (run_id, position),
			KEY project_status (project_id, status)
		) ENGINE=InnoDB {$charset}";

		$statements[] = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('ai_calls') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT UNSIGNED NOT NULL,
			run_id BIGINT UNSIGNED NOT NULL,
			job_id BIGINT UNSIGNED NULL,
			attempt SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			mode VARCHAR(10) NOT NULL,
			provider VARCHAR(40) NOT NULL,
			model VARCHAR(120) NOT NULL DEFAULT '',
			prompt_id VARCHAR(60) NOT NULL,
			prompt_version SMALLINT UNSIGNED NOT NULL,
			outcome VARCHAR(30) NOT NULL,
			http_status SMALLINT UNSIGNED NULL,
			input_tokens INT UNSIGNED NOT NULL DEFAULT 0,
			output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
			cost_micros BIGINT UNSIGNED NOT NULL DEFAULT 0,
			latency_ms INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY run_id (run_id),
			KEY mode_created (mode, created_at),
			KEY project_created (project_id, created_at)
		) ENGINE=InnoDB {$charset}";

		foreach ($statements as $sql) {
			if ($wpdb->query($sql) === false) {
				throw new \RuntimeException('Migracja 0004_ai: ' . $wpdb->last_error);
			}
		}
	}
}
