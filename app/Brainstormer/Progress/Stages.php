<?php

namespace App\Brainstormer\Progress;

use App\Brainstormer\Support\Tables;

/**
 * Definicje etapów 00–13 roadmapy Christie.
 * Zależności: `confirmed` = odczytane z promptu etapu w Christie; `assumed` = domyślna
 * kolejność 00→13 z MASTER.md (do potwierdzenia, gdy dany etap zostanie przekazany).
 */
class Stages
{
	/** @return array<string, array{title: string, depends_on: string[], deps_source: string}> */
	public static function all(): array
	{
		return [
			'00' => ['title' => 'Audyt, architektura i próby techniczne', 'depends_on' => [], 'deps_source' => 'confirmed'],
			'01' => ['title' => 'Fundament aplikacji i trwały postęp', 'depends_on' => ['00'], 'deps_source' => 'confirmed'],
			'02' => ['title' => 'Design system i workspace', 'depends_on' => ['01'], 'deps_source' => 'assumed'],
			'03' => ['title' => 'Projekty i materiały klienta', 'depends_on' => ['02'], 'deps_source' => 'assumed'],
			'04' => ['title' => 'Wspólna baza wiedzy i wersjonowanie', 'depends_on' => ['03'], 'deps_source' => 'assumed'],
			'05' => ['title' => 'Silnik generowania AI', 'depends_on' => ['04'], 'deps_source' => 'assumed'],
			'06' => ['title' => 'Discovery Studio', 'depends_on' => ['05'], 'deps_source' => 'assumed'],
			'07' => ['title' => 'Dwukierunkowa wymiana Discovery z FigJam', 'depends_on' => ['06'], 'deps_source' => 'assumed'],
			'08' => ['title' => 'Synteza Discovery i przegląd wiedzy', 'depends_on' => ['07'], 'deps_source' => 'assumed'],
			'09' => ['title' => 'Generator UX Strategy', 'depends_on' => ['08'], 'deps_source' => 'assumed'],
			'10' => ['title' => 'Generator Marketing Strategy', 'depends_on' => ['08'], 'deps_source' => 'assumed'],
			'11' => ['title' => 'Edytor plansz, autosave i historia', 'depends_on' => ['09', '10'], 'deps_source' => 'confirmed'],
			'12' => ['title' => 'Szablony, personalizacja teł i eksport PDF', 'depends_on' => ['11'], 'deps_source' => 'assumed'],
			'13' => ['title' => 'QA, stabilizacja i przekazanie', 'depends_on' => ['12'], 'deps_source' => 'assumed'],
		];
	}

	/** Dodaje brakujące wiersze i aktualizuje tytuły/zależności; nigdy nie zmienia statusu. */
	public static function seed(): void
	{
		global $wpdb;

		$table = Tables::name('stage_progress');
		$position = 0;

		foreach (self::all() as $id => $stage) {
			$wpdb->query($wpdb->prepare(
				"INSERT INTO {$table} (stage_id, title, position, depends_on, status)
				VALUES (%s, %s, %d, %s, 'pending')
				ON DUPLICATE KEY UPDATE title = VALUES(title), position = VALUES(position), depends_on = VALUES(depends_on)",
				$id,
				$stage['title'],
				$position++,
				implode(',', $stage['depends_on'])
			));
		}
	}
}
