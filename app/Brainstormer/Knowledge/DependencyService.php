<?php

namespace App\Brainstormer\Knowledge;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Zależności wiedza → sekcja raportu (UX / marketing) i zdarzenia zmian.
 * Zmiana zatwierdzonej rewizji tworzy zdarzenie i znaczniki stale dla zależnych sekcji.
 * Ten serwis NIGDY nie modyfikuje treści sekcji — zapisuje wyłącznie `stale_marks`;
 * aktualizacja treści to osobna, jawna decyzja użytkownika w edytorze (etapy 09–11).
 */
class DependencyService
{
	/** Rejestracja zależności sekcji od wpisu (wywoływana przez generator/edytor raportu). */
	public static function link(int $userId, array $project, int $itemId, string $targetType, string $targetId, string $documentType): void
	{
		global $wpdb;

		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Brak uprawnień do edycji projektu.', null, 403);
		}

		if (! preg_match('/^[a-z_]{1,40}$/', $targetType) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $targetId) || ! isset(Catalog::DOCUMENT_TYPES[$documentType])) {
			throw new ValidationException('target_invalid', 'Nieprawidłowy cel zależności.');
		}

		$item = KnowledgeRepository::findById((int) $project['id'], $itemId);

		if (! $item) {
			throw new ValidationException('not_found', 'Wpis nie istnieje w tym projekcie.', null, 404);
		}

		$wpdb->query($wpdb->prepare(
			'INSERT INTO ' . Tables::name('knowledge_dependencies') . ' (project_id, item_id, target_type, target_id, document_type, based_on_revision_id, created_at)
			VALUES (%d, %d, %s, %s, %s, ' . ($item['approved_revision_id'] ? (int) $item['approved_revision_id'] : 'NULL') . ', %s)
			ON DUPLICATE KEY UPDATE based_on_revision_id = VALUES(based_on_revision_id), document_type = VALUES(document_type)',
			(int) $project['id'], $itemId, $targetType, $targetId, $documentType, current_time('mysql', true)
		));
	}

	/**
	 * Zdarzenie zmiany zatwierdzonej rewizji + znaczniki stale dla wszystkich zależnych sekcji.
	 * Wywoływane w transakcji przeglądu. @return array{uuid: string, marks: int}
	 */
	public static function recordChange(int $projectId, int $itemId, ?int $fromRevisionId, ?int $toRevisionId, string $kind, int $userId): array
	{
		global $wpdb;

		$now = current_time('mysql', true);
		$uuid = wp_generate_uuid4();

		$wpdb->insert(Tables::name('knowledge_change_events'), [
			'uuid' => $uuid,
			'project_id' => $projectId,
			'item_id' => $itemId,
			'kind' => $kind,
			'from_revision_id' => $fromRevisionId,
			'to_revision_id' => $toRevisionId,
			'created_by' => $userId,
			'created_at' => $now,
		]);
		$eventId = (int) $wpdb->insert_id;

		$marks = (int) $wpdb->query($wpdb->prepare(
			'INSERT IGNORE INTO ' . Tables::name('stale_marks') . ' (project_id, target_type, target_id, document_type, item_id, event_id, status, created_at)
			SELECT project_id, target_type, target_id, document_type, item_id, %d, %s, %s FROM ' . Tables::name('knowledge_dependencies') . '
			WHERE project_id = %d AND item_id = %d',
			$eventId, 'open', $now, $projectId, $itemId
		));

		return ['uuid' => $uuid, 'marks' => $marks];
	}

	public static function forItem(int $projectId, int $itemId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT d.*, (SELECT COUNT(*) FROM ' . Tables::name('stale_marks') . " m WHERE m.project_id = d.project_id AND m.item_id = d.item_id
				AND m.target_type = d.target_type AND m.target_id = d.target_id AND m.status = 'open') AS open_marks
			FROM " . Tables::name('knowledge_dependencies') . ' d WHERE d.project_id = %d AND d.item_id = %d ORDER BY d.document_type, d.target_id',
			$projectId,
			$itemId
		), ARRAY_A) ?: [];
	}

	/** Otwarte znaczniki stale dla sekcji (dla edytora raportu). */
	public static function staleFor(int $projectId, string $targetType, string $targetId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT m.*, i.uuid AS item_uuid, r.title AS item_title, e.uuid AS event_uuid, e.kind AS event_kind
			FROM ' . Tables::name('stale_marks') . ' m
			JOIN ' . Tables::name('knowledge_items') . ' i ON i.id = m.item_id AND i.project_id = m.project_id
			JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = i.current_revision_id
			JOIN ' . Tables::name('knowledge_change_events') . " e ON e.id = m.event_id
			WHERE m.project_id = %d AND m.target_type = %s AND m.target_id = %s AND m.status = 'open' ORDER BY m.id",
			$projectId,
			$targetType,
			$targetId
		), ARRAY_A) ?: [];
	}

	/** Wszystkie otwarte znaczniki projektu (lista w module Wiedza). */
	public static function openMarks(int $projectId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT m.*, i.uuid AS item_uuid, r.title AS item_title, e.kind AS event_kind, e.created_at AS event_at
			FROM ' . Tables::name('stale_marks') . ' m
			JOIN ' . Tables::name('knowledge_items') . ' i ON i.id = m.item_id AND i.project_id = m.project_id
			JOIN ' . Tables::name('knowledge_revisions') . ' r ON r.id = i.current_revision_id
			JOIN ' . Tables::name('knowledge_change_events') . " e ON e.id = m.event_id
			WHERE m.project_id = %d AND m.status = 'open' ORDER BY m.id DESC LIMIT 200",
			$projectId
		), ARRAY_A) ?: [];
	}

	/** Potwierdzenie przejrzenia znacznika: zależność wskazuje odtąd bieżącą zatwierdzoną rewizję. Treść sekcji bez zmian. */
	public static function acknowledge(int $userId, array $project, int $markId): void
	{
		global $wpdb;

		KnowledgeService::authorize($userId, $project);

		$mark = $wpdb->get_row($wpdb->prepare(
			'SELECT * FROM ' . Tables::name('stale_marks') . " WHERE id = %d AND project_id = %d AND status = 'open'",
			$markId,
			(int) $project['id']
		), ARRAY_A);

		if (! $mark) {
			throw new ValidationException('not_found', 'Znacznik nie istnieje lub został już potwierdzony.', null, 404);
		}

		$wpdb->update(Tables::name('stale_marks'), ['status' => 'acknowledged', 'acknowledged_by' => $userId, 'acknowledged_at' => current_time('mysql', true)], ['id' => $markId]);
		$wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('knowledge_dependencies') . ' d JOIN ' . Tables::name('knowledge_items') . ' i ON i.id = d.item_id
			SET d.based_on_revision_id = i.approved_revision_id WHERE d.project_id = %d AND d.item_id = %d AND d.target_type = %s AND d.target_id = %s',
			(int) $project['id'], (int) $mark['item_id'], $mark['target_type'], $mark['target_id']
		));

		Activity::log($userId, 'knowledge.stale_acknowledged', 'stale_mark', (string) $markId, (int) $project['id']);
	}
}
