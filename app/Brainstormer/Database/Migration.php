<?php

namespace App\Brainstormer\Database;

/**
 * Migracja addytywna: tylko CREATE TABLE IF NOT EXISTS / ADD COLUMN / ADD INDEX.
 * Bez DROP i TRUNCATE.
 */
interface Migration
{
	public function id(): string;

	public function up(\wpdb $wpdb): void;
}
