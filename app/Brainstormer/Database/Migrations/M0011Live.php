<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Wspólna praca na warsztacie: obecność (kto jest na warsztacie i w którym polu pisze) oraz czat zespołu.
 * Wyłącznie addytywnie.
 */
class M0011Live implements Migration
{
	public function id(): string
	{
		return '0011_live';
	}

	public function up(\wpdb $wpdb): void
	{
		$charset = $wpdb->get_charset_collate();

		$statements = [
			'CREATE TABLE IF NOT EXISTS ' . Tables::name('live_presence') . " (
				session_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				project_id BIGINT UNSIGNED NOT NULL,
				field VARCHAR(40) NULL,
				seen_at DATETIME NOT NULL,
				PRIMARY KEY (session_id, user_id),
				KEY project_id (project_id)
			) ENGINE=InnoDB {$charset}",
			'CREATE TABLE IF NOT EXISTS ' . Tables::name('chat_messages') . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL,
				project_id BIGINT UNSIGNED NOT NULL,
				session_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				body TEXT NOT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY uuid (uuid),
				KEY session_id (session_id, id),
				KEY project_id (project_id)
			) ENGINE=InnoDB {$charset}",
		];

		foreach ($statements as $sql) {
			if ($wpdb->query($sql) === false) {
				throw new \RuntimeException('Migracja 0011: ' . $wpdb->last_error);
			}
		}
	}
}
