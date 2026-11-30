<?php

namespace App\Brainstormer\Database;

use App\Brainstormer\Auth\Roles;
use App\Brainstormer\Database\Migrations\M0001Foundation;
use App\Brainstormer\Database\Migrations\M0002Sources;
use App\Brainstormer\Database\Migrations\M0003Knowledge;
use App\Brainstormer\Database\Migrations\M0004Ai;
use App\Brainstormer\Database\Migrations\M0005Discovery;
use App\Brainstormer\Database\Migrations\M0006Figjam;
use App\Brainstormer\Database\Migrations\M0007Synthesis;
use App\Brainstormer\Database\Migrations\M0008Strategy;
use App\Brainstormer\Database\Migrations\M0009Themes;
use App\Brainstormer\Database\Migrations\M0010ListIndexes;
use App\Brainstormer\Database\Migrations\M0011Live;
use App\Brainstormer\Database\Migrations\M0012AnswerNotes;
use App\Brainstormer\Database\Migrations\M0013WorkshopNotes;
use App\Brainstormer\Database\Migrations\M0014ConceptCases;
use App\Brainstormer\Database\Migrations\M0015CaseDetails;
use App\Brainstormer\Database\Migrations\M0016CaseSnapshot;
use App\Brainstormer\Progress\Stages;
use App\Brainstormer\Support\Tables;

/**
 * Idempotentny migrator: kolejne uruchomienie bez nowych migracji = no-op.
 * Uruchamiany wyłącznie z WP-CLI (`wp bstorm migrate`), po backupie bazy.
 */
class Migrator
{
	/** @return Migration[] */
	public static function migrations(): array
	{
		return [
			new M0001Foundation(),
			new M0002Sources(),
			new M0003Knowledge(),
			new M0004Ai(),
			new M0005Discovery(),
			new M0006Figjam(),
			new M0007Synthesis(),
			new M0008Strategy(),
			new M0009Themes(),
			new M0010ListIndexes(),
			new M0011Live(),
			new M0012AnswerNotes(),
			new M0013WorkshopNotes(),
			new M0014ConceptCases(),
			new M0015CaseDetails(),
			new M0016CaseSnapshot(),
		];
	}

	/**
	 * @return array{applied: string[], skipped: string[]}
	 */
	public static function run(): array
	{
		global $wpdb;

		$lock = $wpdb->get_var("SELECT GET_LOCK('bstorm_migrate', 10)");

		if ((string) $lock !== '1') {
			throw new \RuntimeException('Inna migracja jest w toku (brak blokady bstorm_migrate).');
		}

		try {
			self::ensureLedger($wpdb);

			$done = $wpdb->get_col('SELECT migration FROM ' . Tables::name('migrations'));
			$batch = (int) $wpdb->get_var('SELECT COALESCE(MAX(batch), 0) FROM ' . Tables::name('migrations')) + 1;
			$result = ['applied' => [], 'skipped' => []];

			foreach (self::migrations() as $migration) {
				if (in_array($migration->id(), $done, true)) {
					$result['skipped'][] = $migration->id();
					continue;
				}

				$migration->up($wpdb);

				$wpdb->insert(Tables::name('migrations'), [
					'migration' => $migration->id(),
					'batch' => $batch,
					'applied_at' => current_time('mysql', true),
				]);

				$result['applied'][] = $migration->id();
			}

			Roles::sync();
			Stages::seed();
			update_option('bstorm_schema_version', count($done) + count($result['applied']), false);

			return $result;
		} finally {
			$wpdb->query("SELECT RELEASE_LOCK('bstorm_migrate')");
		}
	}

	/** @return array<int, array{migration: string, batch: int, applied_at: string}> */
	public static function status(): array
	{
		global $wpdb;

		self::ensureLedger($wpdb);

		return $wpdb->get_results('SELECT migration, batch, applied_at FROM ' . Tables::name('migrations') . ' ORDER BY id', ARRAY_A);
	}

	private static function ensureLedger(\wpdb $wpdb): void
	{
		$wpdb->query('CREATE TABLE IF NOT EXISTS ' . Tables::name('migrations') . ' (
			id INT UNSIGNED NOT NULL AUTO_INCREMENT,
			migration VARCHAR(100) NOT NULL,
			batch INT UNSIGNED NOT NULL,
			applied_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY migration (migration)
		) ENGINE=InnoDB ' . $wpdb->get_charset_collate());
	}
}
