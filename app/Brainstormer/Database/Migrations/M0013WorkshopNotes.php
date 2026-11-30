<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/** Wspólne notatki warsztatu (panel obok pytań, widoczne dla całego zespołu). Wyłącznie addytywnie. */
class M0013WorkshopNotes implements Migration
{
	public function id(): string
	{
		return '0013_workshop_notes';
	}

	public function up(\wpdb $wpdb): void
	{
		$sql = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('workshop_notes') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			project_id BIGINT UNSIGNED NOT NULL,
			session_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			body TEXT NOT NULL,
			status VARCHAR(10) NOT NULL DEFAULT 'active',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uuid (uuid),
			KEY session_status (session_id, status, id),
			KEY project_id (project_id)
		) ENGINE=InnoDB " . $wpdb->get_charset_collate();

		if ($wpdb->query($sql) === false) {
			throw new \RuntimeException('Migracja 0013: ' . $wpdb->last_error);
		}
	}
}
