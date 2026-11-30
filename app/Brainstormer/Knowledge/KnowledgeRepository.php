<?php

namespace App\Brainstormer\Knowledge;

use App\Brainstormer\Support\Tables;

/**
 * Odczyt wiedzy. Każde zapytanie jest zawężone do project_id (izolacja projektów).
 * „Bieżąca” rewizja = ostatnio zapisana; „zatwierdzona” = ta, której używają snapshoty i raporty.
 */
class KnowledgeRepository
{
	private const ITEM_SELECT = 'SELECT i.*, r.uuid AS revision_uuid, r.revision_no, r.type, r.title, r.body, r.confidence, r.evidence, r.evidence_note,
		r.status, r.change_note, r.created_at AS revision_created_at, r.created_by AS revision_created_by,
		ar.revision_no AS approved_revision_no';

	/** Wpisy projektu; $limit/$offset = stronicowanie listy (Paging). */
	public static function forProject(int $projectId, array $filters = [], int $limit = 500, int $offset = 0): array
	{
		global $wpdb;

		$where = self::listWhere($projectId, $filters);

		return $wpdb->get_results(self::ITEM_SELECT . ',
			(SELECT COUNT(*) FROM ' . Tables::name('knowledge_source_refs') . ' x WHERE x.revision_id = r.id) AS ref_count,
			(SELECT COUNT(*) FROM ' . Tables::name('knowledge_conflicts') . " c WHERE c.status = 'open' AND (c.item_a_id = i.id OR c.item_b_id = i.id)) AS open_conflicts,
			(SELECT COUNT(*) FROM " . Tables::name('knowledge_pending_edits') . ' p WHERE p.item_id = i.id AND p.resolved_at IS NULL) AS pending_edits
			FROM ' . Tables::name('knowledge_items') . ' i
			JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = i.current_revision_id AND r.project_id = i.project_id
			LEFT JOIN ' . Tables::name('knowledge_revisions') . " ar ON ar.id = i.approved_revision_id AND ar.project_id = i.project_id
			WHERE {$where} ORDER BY i.category, r.title, i.id " . $wpdb->prepare('LIMIT %d OFFSET %d', max(1, $limit), max(0, $offset)), ARRAY_A) ?: [];
	}

	public static function countForProject(int $projectId, array $filters = []): int
	{
		global $wpdb;

		return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Tables::name('knowledge_items') . ' i
			JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = i.current_revision_id AND r.project_id = i.project_id
			WHERE ' . self::listWhere($projectId, $filters));
	}

	private static function listWhere(int $projectId, array $filters): string
	{
		global $wpdb;

		$where = $wpdb->prepare('i.project_id = %d', $projectId);

		foreach (['category' => 'i.category', 'type' => 'r.type', 'status' => 'r.status'] as $key => $column) {
			if (! empty($filters[$key])) {
				$where .= $wpdb->prepare(" AND {$column} = %s", $filters[$key]);
			}
		}

		if (! empty($filters['q'])) {
			$like = '%' . $wpdb->esc_like($filters['q']) . '%';
			$where .= $wpdb->prepare(' AND (r.title LIKE %s OR r.body LIKE %s)', $like, $like);
		}

		return $where;
	}

	public static function find(int $projectId, string $uuid): ?array
	{
		global $wpdb;

		if (! wp_is_uuid($uuid)) {
			return null;
		}

		return $wpdb->get_row($wpdb->prepare(self::ITEM_SELECT . '
			FROM ' . Tables::name('knowledge_items') . ' i
			JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = i.current_revision_id AND r.project_id = i.project_id
			LEFT JOIN ' . Tables::name('knowledge_revisions') . ' ar ON ar.id = i.approved_revision_id AND ar.project_id = i.project_id
			WHERE i.project_id = %d AND i.uuid = %s', $projectId, $uuid), ARRAY_A) ?: null;
	}

	public static function findById(int $projectId, int $id): ?array
	{
		global $wpdb;

		$uuid = $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . Tables::name('knowledge_items') . ' WHERE project_id = %d AND id = %d', $projectId, $id));

		return $uuid ? self::find($projectId, $uuid) : null;
	}

	public static function revisions(int $projectId, int $itemId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT r.*, u.display_name AS author, rv.display_name AS reviewer,
				(SELECT COUNT(*) FROM ' . Tables::name('knowledge_source_refs') . ' x WHERE x.revision_id = r.id) AS ref_count
			FROM ' . Tables::name('knowledge_revisions') . " r
			LEFT JOIN {$wpdb->users} u ON u.ID = r.created_by
			LEFT JOIN {$wpdb->users} rv ON rv.ID = r.reviewed_by
			WHERE r.project_id = %d AND r.item_id = %d ORDER BY r.revision_no DESC",
			$projectId,
			$itemId
		), ARRAY_A) ?: [];
	}

	public static function revision(int $projectId, int $itemId, int $revisionNo): ?array
	{
		global $wpdb;

		return $wpdb->get_row($wpdb->prepare(
			'SELECT * FROM ' . Tables::name('knowledge_revisions') . ' WHERE project_id = %d AND item_id = %d AND revision_no = %d',
			$projectId,
			$itemId,
			$revisionNo
		), ARRAY_A) ?: null;
	}

	public static function revisionById(int $projectId, int $revisionId): ?array
	{
		global $wpdb;

		return $wpdb->get_row($wpdb->prepare(
			'SELECT * FROM ' . Tables::name('knowledge_revisions') . ' WHERE project_id = %d AND id = %d',
			$projectId,
			$revisionId
		), ARRAY_A) ?: null;
	}

	/** @return array<string, int> liczba wpisów wg statusu bieżącej rewizji */
	public static function statusCounts(int $projectId): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT r.status, COUNT(*) AS n FROM ' . Tables::name('knowledge_items') . ' i
			JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = i.current_revision_id
			WHERE i.project_id = %d GROUP BY r.status',
			$projectId
		), ARRAY_A) ?: [];

		return array_map('intval', array_column($rows, 'n', 'status'));
	}

	public static function pendingEdits(int $projectId, ?int $itemId = null, bool $openOnly = true): array
	{
		global $wpdb;

		$sql = 'SELECT p.*, u.display_name AS author, i.uuid AS item_uuid FROM ' . Tables::name('knowledge_pending_edits') . ' p
			JOIN ' . Tables::name('knowledge_items') . " i ON i.id = p.item_id AND i.project_id = p.project_id
			LEFT JOIN {$wpdb->users} u ON u.ID = p.created_by
			WHERE " . $wpdb->prepare('p.project_id = %d', $projectId);

		if ($itemId !== null) {
			$sql .= $wpdb->prepare(' AND p.item_id = %d', $itemId);
		}

		if ($openOnly) {
			$sql .= ' AND p.resolved_at IS NULL';
		}

		return $wpdb->get_results($sql . ' ORDER BY p.id DESC', ARRAY_A) ?: [];
	}

	public static function pendingEdit(int $projectId, string $uuid): ?array
	{
		global $wpdb;

		if (! wp_is_uuid($uuid)) {
			return null;
		}

		return $wpdb->get_row($wpdb->prepare(
			'SELECT * FROM ' . Tables::name('knowledge_pending_edits') . ' WHERE project_id = %d AND uuid = %s',
			$projectId,
			$uuid
		), ARRAY_A) ?: null;
	}

	/** Lista wpisów do selecta (np. zgłoszenie konfliktu). */
	public static function choices(int $projectId, int $excludeId = 0): array
	{
		$out = [];

		foreach (self::forProject($projectId) as $item) {
			if ((int) $item['id'] !== $excludeId) {
				$out[$item['uuid']] = sprintf('%s — %s (%s)', $item['title'], Catalog::label(Catalog::TYPES, $item['type']), Catalog::label(Catalog::CATEGORIES, $item['category']));
			}
		}

		return $out;
	}
}
