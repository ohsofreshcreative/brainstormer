<?php

namespace App\Brainstormer\Knowledge;

use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Snapshot wiedzy = rewizja projektu: lista wskaźników (wpis → zatwierdzona rewizja) w chwili utworzenia.
 * Rewizje są niemutowalne, więc snapshot zawsze odtwarza dawny stan, niezależnie od późniejszych edycji.
 * Suma kontrolna (SHA-256 par wpis/rewizja) pozwala wykryć naruszenie zapisu snapshotu.
 */
class SnapshotService
{
	public static function create(int $userId, array $project, string $label): array
	{
		global $wpdb;

		KnowledgeService::authorize($userId, $project);
		$label = trim(mb_substr(sanitize_text_field($label), 0, 190));
		$projectId = (int) $project['id'];
		$now = current_time('mysql', true);

		if ($label === '') {
			$label = 'Snapshot ' . wp_date('Y-m-d H:i');
		}

		$wpdb->query('START TRANSACTION');

		try {
			// Spójny odczyt zatwierdzonych rewizji (blokada współdzielona na czas tworzenia snapshotu)
			$pairs = $wpdb->get_results($wpdb->prepare(
				'SELECT i.id AS item_id, i.uuid AS item_uuid, r.id AS revision_id, r.uuid AS revision_uuid FROM ' . Tables::name('knowledge_items') . ' i
				JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = i.approved_revision_id AND r.project_id = i.project_id
				WHERE i.project_id = %d ORDER BY i.uuid LOCK IN SHARE MODE',
				$projectId
			), ARRAY_A) ?: [];

			if ($pairs === []) {
				throw new ValidationException('nothing_approved', 'Brak zatwierdzonych wpisów — snapshot zawiera wyłącznie wiedzę zatwierdzoną.', 'label');
			}

			$uuid = wp_generate_uuid4();
			$wpdb->insert(Tables::name('knowledge_snapshots'), [
				'uuid' => $uuid,
				'project_id' => $projectId,
				'label' => $label,
				'item_count' => count($pairs),
				'checksum' => self::checksum($pairs),
				'created_by' => $userId,
				'created_at' => $now,
			]);
			$snapshotId = (int) $wpdb->insert_id;

			foreach ($pairs as $pair) {
				$wpdb->insert(Tables::name('knowledge_snapshot_items'), ['snapshot_id' => $snapshotId, 'item_id' => (int) $pair['item_id'], 'revision_id' => (int) $pair['revision_id']]);
			}

			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		Activity::log($userId, 'knowledge.snapshot', 'knowledge_snapshot', $uuid, $projectId, ['items' => count($pairs)]);

		return self::find($projectId, $uuid);
	}

	public static function forProject(int $projectId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT s.*, u.display_name AS author FROM ' . Tables::name('knowledge_snapshots') . " s
			LEFT JOIN {$wpdb->users} u ON u.ID = s.created_by WHERE s.project_id = %d ORDER BY s.id DESC",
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
			'SELECT s.*, u.display_name AS author FROM ' . Tables::name('knowledge_snapshots') . " s
			LEFT JOIN {$wpdb->users} u ON u.ID = s.created_by WHERE s.project_id = %d AND s.uuid = %s",
			$projectId,
			$uuid
		), ARRAY_A) ?: null;
	}

	/** Treść snapshotu: rewizje przypięte w chwili utworzenia (nie bieżące). */
	public static function items(int $projectId, int $snapshotId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT i.uuid AS item_uuid, r.*, i.current_revision_id, i.approved_revision_id
			FROM ' . Tables::name('knowledge_snapshot_items') . ' si
			JOIN ' . Tables::name('knowledge_snapshots') . ' s ON s.id = si.snapshot_id AND s.project_id = %d
			JOIN ' . Tables::name('knowledge_items') . ' i ON i.id = si.item_id AND i.project_id = s.project_id
			JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = si.revision_id AND r.project_id = s.project_id
			WHERE si.snapshot_id = %d ORDER BY r.category, r.title',
			$projectId,
			$snapshotId
		), ARRAY_A) ?: [];
	}

	/** Weryfikacja integralności: suma przeliczona z zapisanych par = zapisana suma. */
	public static function verify(int $projectId, array $snapshot): bool
	{
		$pairs = array_map(fn ($row) => ['item_uuid' => $row['item_uuid'], 'revision_uuid' => $row['uuid']], self::items($projectId, (int) $snapshot['id']));
		usort($pairs, fn ($a, $b) => strcmp($a['item_uuid'], $b['item_uuid']));

		return hash_equals($snapshot['checksum'], self::checksum($pairs)) && count($pairs) === (int) $snapshot['item_count'];
	}

	private static function checksum(array $pairs): string
	{
		return hash('sha256', implode("\n", array_map(fn ($p) => $p['item_uuid'] . ':' . $p['revision_uuid'], $pairs)));
	}
}
