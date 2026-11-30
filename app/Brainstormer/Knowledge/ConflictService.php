<?php

namespace App\Brainstormer\Knowledge;

use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Rozbieżne źródła: dwa wpisy, które sobie przeczą, są zachowane obok siebie jako konflikt
 * do rozstrzygnięcia (żaden nie jest automatycznie nadpisany). Wpis z otwartym konfliktem
 * nie może zostać zatwierdzony. Rozstrzygnięcie wymaga decyzji i uzasadnienia.
 */
class ConflictService
{
	public static function open(int $userId, array $project, array $itemA, array $itemB, string $description): array
	{
		global $wpdb;

		KnowledgeService::authorize($userId, $project);
		$description = trim(mb_substr(sanitize_textarea_field($description), 0, 1000));

		if ((int) $itemA['id'] === (int) $itemB['id']) {
			throw new ValidationException('same_item', 'Wybierz inny wpis niż bieżący.', 'other');
		}

		if ((int) $itemA['project_id'] !== (int) $project['id'] || (int) $itemB['project_id'] !== (int) $project['id']) {
			throw new ValidationException('not_found', 'Wpis nie istnieje w tym projekcie.', 'other', 404);
		}

		if ($description === '') {
			throw new ValidationException('description_required', 'Opisz, na czym polega rozbieżność.', 'description');
		}

		$exists = (int) $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM ' . Tables::name('knowledge_conflicts') . " WHERE project_id = %d AND status = 'open'
			AND ((item_a_id = %d AND item_b_id = %d) OR (item_a_id = %d AND item_b_id = %d))",
			(int) $project['id'], (int) $itemA['id'], (int) $itemB['id'], (int) $itemB['id'], (int) $itemA['id']
		));

		if ($exists) {
			throw new ValidationException('conflict_exists', 'Te wpisy mają już otwarty konflikt.', 'other', 409);
		}

		$uuid = wp_generate_uuid4();
		$wpdb->insert(Tables::name('knowledge_conflicts'), [
			'uuid' => $uuid,
			'project_id' => (int) $project['id'],
			'item_a_id' => (int) $itemA['id'],
			'item_b_id' => (int) $itemB['id'],
			'revision_a_id' => (int) $itemA['current_revision_id'],
			'revision_b_id' => (int) $itemB['current_revision_id'],
			'description' => $description,
			'status' => 'open',
			'created_by' => $userId,
			'created_at' => current_time('mysql', true),
		]);

		Activity::log($userId, 'knowledge.conflict_open', 'knowledge_conflict', $uuid, (int) $project['id']);

		return self::find((int) $project['id'], $uuid);
	}

	public static function resolve(int $userId, array $project, array $conflict, string $resolution, string $note): void
	{
		global $wpdb;

		KnowledgeService::authorize($userId, $project);
		$note = trim(mb_substr(sanitize_textarea_field($note), 0, 1000));

		if ($conflict['status'] !== 'open') {
			throw new ValidationException('conflict_resolved', 'Ten konflikt został już rozstrzygnięty.', null, 409);
		}

		if (! isset(Catalog::CONFLICT_RESOLUTIONS[$resolution])) {
			throw new ValidationException('resolution_invalid', 'Wybierz rozstrzygnięcie.', 'resolution');
		}

		if (mb_strlen($note) < 3) {
			throw new ValidationException('note_required', 'Uzasadnij rozstrzygnięcie (np. które źródło jest nowsze lub wiarygodniejsze).', 'note');
		}

		// Najpierw zamknięcie konfliktu (warunkowo — dwie sesje nie rozstrzygną go podwójnie), potem odrzucenie przegranego wpisu.
		$closed = $wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('knowledge_conflicts') . " SET status = 'resolved', resolution = %s, resolution_note = %s, resolved_by = %d, resolved_at = %s
			WHERE id = %d AND project_id = %d AND status = 'open'",
			$resolution, $note, $userId, current_time('mysql', true), (int) $conflict['id'], (int) $project['id']
		));

		if ($closed !== 1) {
			throw new ValidationException('conflict_resolved', 'Ten konflikt został już rozstrzygnięty.', null, 409);
		}

		$loser = ['keep_a' => (int) $conflict['item_b_id'], 'keep_b' => (int) $conflict['item_a_id']][$resolution] ?? null;

		if ($loser !== null) {
			$current = KnowledgeRepository::findById((int) $project['id'], $loser);

			if ($current && $current['status'] !== 'rejected') {
				try {
					KnowledgeService::rejectCurrent($userId, $project, $loser, 'Konflikt źródeł: ' . $note);
				} catch (\Throwable $e) {
					// Kompensacja: konflikt wraca do otwartych, żeby decyzja nie zginęła w połowie.
					$wpdb->update(Tables::name('knowledge_conflicts'), ['status' => 'open', 'resolution' => null, 'resolution_note' => null, 'resolved_by' => null, 'resolved_at' => null], ['id' => (int) $conflict['id']]);
					throw $e;
				}
			}
		}

		Activity::log($userId, 'knowledge.conflict_resolve', 'knowledge_conflict', $conflict['uuid'], (int) $project['id'], ['resolution' => $resolution]);
	}

	public static function forProject(int $projectId, ?string $status = null): array
	{
		global $wpdb;

		return $wpdb->get_results(self::select() . $wpdb->prepare(' WHERE c.project_id = %d', $projectId)
			. ($status ? $wpdb->prepare(' AND c.status = %s', $status) : '') . ' ORDER BY c.status = \'open\' DESC, c.id DESC', ARRAY_A) ?: [];
	}

	public static function forItem(int $projectId, int $itemId): array
	{
		global $wpdb;

		return $wpdb->get_results(self::select() . $wpdb->prepare(' WHERE c.project_id = %d AND (c.item_a_id = %d OR c.item_b_id = %d)', $projectId, $itemId, $itemId)
			. ' ORDER BY c.id DESC', ARRAY_A) ?: [];
	}

	public static function find(int $projectId, string $uuid): ?array
	{
		global $wpdb;

		if (! wp_is_uuid($uuid)) {
			return null;
		}

		return $wpdb->get_row(self::select() . $wpdb->prepare(' WHERE c.project_id = %d AND c.uuid = %s', $projectId, $uuid), ARRAY_A) ?: null;
	}

	public static function openCountForItem(int $projectId, int $itemId): int
	{
		global $wpdb;

		return (int) $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM ' . Tables::name('knowledge_conflicts') . " WHERE project_id = %d AND status = 'open' AND (item_a_id = %d OR item_b_id = %d)",
			$projectId,
			$itemId,
			$itemId
		));
	}

	private static function select(): string
	{
		return 'SELECT c.*, ia.uuid AS item_a_uuid, ib.uuid AS item_b_uuid,
			ra.title AS title_a, ra.body AS body_a, ra.type AS type_a, ra.revision_no AS revision_a_no,
			rb.title AS title_b, rb.body AS body_b, rb.type AS type_b, rb.revision_no AS revision_b_no
			FROM ' . Tables::name('knowledge_conflicts') . ' c
			JOIN ' . Tables::name('knowledge_items') . ' ia ON ia.id = c.item_a_id AND ia.project_id = c.project_id
			JOIN ' . Tables::name('knowledge_items') . ' ib ON ib.id = c.item_b_id AND ib.project_id = c.project_id
			JOIN ' . Tables::name('knowledge_revisions') . ' ra ON ra.id = c.revision_a_id
			JOIN ' . Tables::name('knowledge_revisions') . ' rb ON rb.id = c.revision_b_id';
	}
}
