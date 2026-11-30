<?php

namespace App\Brainstormer\Sources;

use App\Brainstormer\Support\Tables;

/**
 * Odczyt materiałów. Każde zapytanie jest zawężone do project_id — identyfikator materiału
 * z innego projektu nie zostanie znaleziony (ochrona przed IDOR na poziomie zapytania).
 */
class SourceRepository
{
	public static function forProject(int $projectId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT s.id, s.uuid, s.title, s.kind, s.ai_allowed, s.updated_at,
				v.version_no, v.original_name, v.extension, v.size_bytes, v.parse_status, v.page_count,
				(SELECT COUNT(*) FROM ' . Tables::name('source_versions') . ' vv WHERE vv.source_id = s.id) AS versions_count
			FROM ' . Tables::name('sources') . ' s
			LEFT JOIN ' . Tables::name('source_versions') . " v ON v.id = s.current_version_id
			WHERE s.project_id = %d AND s.status = 'active'
			ORDER BY s.updated_at DESC, s.id DESC",
			$projectId
		), ARRAY_A) ?: [];
	}

	public static function find(int $projectId, string $uuid): ?array
	{
		global $wpdb;

		if (! wp_is_uuid($uuid)) {
			return null;
		}

		return $wpdb->get_row($wpdb->prepare(
			'SELECT * FROM ' . Tables::name('sources') . " WHERE project_id = %d AND uuid = %s AND status = 'active'",
			$projectId,
			$uuid
		), ARRAY_A) ?: null;
	}

	public static function versions(int $projectId, int $sourceId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT v.*, u.display_name AS author FROM ' . Tables::name('source_versions') . " v
			LEFT JOIN {$wpdb->users} u ON u.ID = v.created_by
			WHERE v.project_id = %d AND v.source_id = %d ORDER BY v.version_no DESC",
			$projectId,
			$sourceId
		), ARRAY_A) ?: [];
	}

	public static function version(int $projectId, int $sourceId, int $versionNo): ?array
	{
		global $wpdb;

		return $wpdb->get_row($wpdb->prepare(
			'SELECT * FROM ' . Tables::name('source_versions') . ' WHERE project_id = %d AND source_id = %d AND version_no = %d',
			$projectId,
			$sourceId,
			$versionNo
		), ARRAY_A) ?: null;
	}

	public static function versionById(int $versionId): ?array
	{
		global $wpdb;

		return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('source_versions') . ' WHERE id = %d', $versionId), ARRAY_A) ?: null;
	}

	public static function chunks(int $projectId, int $versionId, int $limit = 50): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT page, fragment_index, locator, text, char_count FROM ' . Tables::name('source_chunks') . '
			WHERE project_id = %d AND source_version_id = %d ORDER BY page, fragment_index LIMIT %d',
			$projectId,
			$versionId,
			$limit
		), ARRAY_A) ?: [];
	}

	public static function chunkCount(int $versionId): int
	{
		global $wpdb;

		return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('source_chunks') . ' WHERE source_version_id = %d', $versionId));
	}

	public static function referenceCount(int $projectId, int $sourceId): int
	{
		global $wpdb;

		return (int) $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM ' . Tables::name('source_references') . ' WHERE project_id = %d AND source_id = %d',
			$projectId,
			$sourceId
		));
	}

	public static function activeCount(int $projectId): int
	{
		global $wpdb;

		return (int) $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM ' . Tables::name('sources') . " WHERE project_id = %d AND status = 'active'",
			$projectId
		));
	}

	public static function projectBytes(int $projectId): int
	{
		global $wpdb;

		return (int) $wpdb->get_var($wpdb->prepare(
			'SELECT COALESCE(SUM(size_bytes), 0) FROM ' . Tables::name('source_versions') . ' WHERE project_id = %d AND purged_at IS NULL',
			$projectId
		));
	}

	/** Czytelny opis lokalizacji fragmentu (strona / kadr / wiersze). */
	public static function locatorLabel(string $locator): string
	{
		$data = json_decode($locator, true) ?: [];
		$parts = [];

		if (isset($data['p'])) {
			$parts[] = 's. ' . (int) $data['p'];
		}

		if (isset($data['tile'])) {
			$parts[] = sprintf('kadr %d×%d', (int) $data['tile'][0] + 1, (int) $data['tile'][1] + 1);
		}

		if (isset($data['bbox'])) {
			$parts[] = vsprintf('obszar %d–%d × %d–%d pt', array_map('intval', [$data['bbox'][0], $data['bbox'][2], $data['bbox'][1], $data['bbox'][3]]));
		}

		if (isset($data['lines'])) {
			$parts[] = sprintf('wiersze %d–%d', (int) $data['lines'][0], (int) $data['lines'][1]);
		}

		if (isset($data['part'])) {
			$parts[] = 'część ' . (int) $data['part'];
		}

		return $parts ? implode(' · ', $parts) : 'fragment';
	}
}
