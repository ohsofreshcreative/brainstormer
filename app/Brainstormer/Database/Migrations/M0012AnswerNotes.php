<?php

namespace App\Brainstormer\Database\Migrations;

use App\Brainstormer\Database\Migration;
use App\Brainstormer\Support\Tables;

/**
 * Odpowiedzi klienta wpisywane równolegle przez kilka osób: każda osoba ma własny wpis przy pytaniu,
 * a oficjalna odpowiedź (discovery_answers) jest z nich składana. Wyłącznie addytywnie.
 */
class M0012AnswerNotes implements Migration
{
	public function id(): string
	{
		return '0012_answer_notes';
	}

	public function up(\wpdb $wpdb): void
	{
		$sql = 'CREATE TABLE IF NOT EXISTS ' . Tables::name('answer_notes') . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT UNSIGNED NOT NULL,
			session_id BIGINT UNSIGNED NOT NULL,
			question_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			text TEXT NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY question_user (question_id, user_id),
			KEY session_id (session_id),
			KEY project_id (project_id)
		) ENGINE=InnoDB " . $wpdb->get_charset_collate();

		if ($wpdb->query($sql) === false) {
			throw new \RuntimeException('Migracja 0012: ' . $wpdb->last_error);
		}
	}
}
