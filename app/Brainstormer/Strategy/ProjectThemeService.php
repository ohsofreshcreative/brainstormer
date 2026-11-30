<?php

namespace App\Brainstormer\Strategy;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Ustawienia motywu na poziomie projektu (per typ raportu) — „zmiana globalna”. Zapis z optimistic lock;
 * przed zapisem podgląd zakresu: ile plansz zmieni wygląd, a które zostają (własne tło planszy albo ustawienie
 * dokumentu — wyjątki są zachowane). Rewizje dokumentów nie są modyfikowane; eksport zapisuje rozstrzygnięty motyw
 * w snapshocie, więc późniejsza zmiana projektu nie zmienia gotowego PDF.
 */
class ProjectThemeService
{
	public static function get(int $projectId, string $type): array
	{
		global $wpdb;

		$row = $wpdb->get_row($wpdb->prepare('SELECT settings, lock_version, updated_at FROM ' . Tables::name('project_themes') . ' WHERE project_id = %d AND doc_type = %s', $projectId, $type), ARRAY_A);
		$settings = $row ? json_decode($row['settings'], true) : [];

		return ['settings' => is_array($settings) ? $settings : [], 'lock' => $row ? (int) $row['lock_version'] : 0, 'updated_at' => $row['updated_at'] ?? null];
	}

	/** Normalizacja formularza; `reset` = lista kluczy wracających do dziedziczenia z szablonu. */
	public static function normalize(int $projectId, string $type, array $raw): array
	{
		$current = self::get($projectId, $type)['settings'];
		$used = array_values(array_filter(array_map(fn ($s) => ($current[$s]['image']['asset'] ?? null), array_keys(Theme::SLOTS))));

		return Theme::overrides($raw, $type, AssetService::allowed($projectId, $used));
	}

	public static function save(int $userId, array $project, string $type, array $settings, int $lock): array
	{
		global $wpdb;

		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do zmiany szablonów tego projektu.', null, 403);
		}

		$pid = (int) $project['id'];
		$table = Tables::name('project_themes');
		$now = gmdate('Y-m-d H:i:s');
		$json = wp_json_encode($settings, JSON_UNESCAPED_UNICODE);

		if ($lock === 0) {
			$ok = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$table} (project_id, doc_type, settings, lock_version, updated_by, updated_at) VALUES (%d, %s, %s, 1, %d, %s)", $pid, $type, $json, $userId, $now));
		} else {
			$ok = $wpdb->query($wpdb->prepare("UPDATE {$table} SET settings = %s, lock_version = lock_version + 1, updated_by = %d, updated_at = %s WHERE project_id = %d AND doc_type = %s AND lock_version = %d", $json, $userId, $now, $pid, $type, $lock));
		}

		if ($ok !== 1) {
			throw new ValidationException('theme_changed', 'Ustawienia szablonu zmieniły się w innej sesji — odśwież stronę i sprawdź podgląd ponownie.', null, 409);
		}

		Activity::log($userId, 'theme.project_save', 'project_theme', $type, $pid, ['keys' => array_keys($settings)]);

		return self::get($pid, $type);
	}

	/**
	 * Podgląd zakresu zmiany globalnej: per dokument danego typu — liczba plansz, które zmienią tło/stopkę,
	 * plansz z własnym tłem (zostają) i slotów nadpisanych w dokumencie (zostają).
	 */
	public static function scope(int $projectId, string $type, array $before, array $after): array
	{
		$docs = [];
		$total = ['changed' => 0, 'exceptions' => 0, 'pages' => 0];

		foreach (DocumentService::forProject($projectId, $type) as $row) {
			$doc = DocumentService::find($projectId, $row['uuid']);
			$content = $doc['content'];
			$docTheme = $content['theme'] ?? [];
			$old = Theme::resolve($type, $before, $docTheme);
			$new = Theme::resolve($type, $after, $docTheme);
			$item = ['title' => $content['title'], 'uuid' => $doc['uuid'], 'changed' => 0, 'exceptions' => 0, 'pages' => 0, 'document_overrides' => array_keys(array_intersect_key($docTheme, Theme::SLOTS + ['brand' => 1, 'preset' => 1]))];
			$brandChanged = $old['brand'] !== $new['brand'];

			foreach (array_merge([$content['cover']], ...array_map(fn ($s) => $s['hidden'] ? [] : $s['pages'], $content['sections'])) as $page) {
				if (! empty($page['hidden'])) {
					continue;
				}

				$item['pages']++;
				$slot = Theme::slotFor($page);

				if (isset($page['background'])) {
					$item['exceptions']++;
					$item['changed'] += $brandChanged ? 1 : 0;
				} elseif ($old[$slot] !== $new[$slot] || $brandChanged || $old['preset']['id'] !== $new['preset']['id']) {
					$item['changed']++;
				}
			}

			foreach (['changed', 'exceptions', 'pages'] as $k) {
				$total[$k] += $item[$k];
			}

			$docs[] = $item;
		}

		return ['documents' => $docs, 'total' => $total];
	}
}
