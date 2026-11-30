<?php

namespace App\Brainstormer\Figjam;

use App\Brainstormer\Support\Tables;

/**
 * Trwałe powiązanie sesji z boardem (file_key) i mapa obiekt Discovery ↔ node FigJam.
 * Wpisy nigdy nie są usuwane z powodu braku node na boardzie — dostają status `missing`.
 */
class NodeMap
{
	public static function binding(int $sessionId, string $fileKey): ?array
	{
		global $wpdb;

		return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('figjam_bindings') . ' WHERE session_id = %d AND file_key = %s', $sessionId, $fileKey), ARRAY_A) ?: null;
	}

	/** @return array<int, array> powiązania sesji z licznikami mapy */
	public static function bindings(int $projectId, int $sessionId): array
	{
		global $wpdb;
		$map = Tables::name('figjam_node_map');

		return $wpdb->get_results($wpdb->prepare(
			'SELECT b.*, (SELECT COUNT(*) FROM ' . $map . " m WHERE m.binding_id = b.id AND m.status = 'active') AS active_nodes,
			(SELECT COUNT(*) FROM " . $map . " m WHERE m.binding_id = b.id AND m.status = 'missing') AS missing_nodes
			FROM " . Tables::name('figjam_bindings') . ' b WHERE b.project_id = %d AND b.session_id = %d ORDER BY b.updated_at DESC',
			$projectId,
			$sessionId
		), ARRAY_A) ?: [];
	}

	public static function ensureBinding(int $userId, array $project, array $session, string $fileKey, ?string $pageId): array
	{
		global $wpdb;

		$existing = self::binding((int) $session['id'], $fileKey);
		$now = current_time('mysql', true);

		if ($existing) {
			$wpdb->update(Tables::name('figjam_bindings'), ['page_id' => $pageId ?? $existing['page_id'], 'updated_at' => $now], ['id' => (int) $existing['id']]);

			return self::binding((int) $session['id'], $fileKey);
		}

		$wpdb->insert(Tables::name('figjam_bindings'), [
			'uuid' => wp_generate_uuid4(),
			'project_id' => (int) $project['id'],
			'session_id' => (int) $session['id'],
			'file_key' => $fileKey,
			'page_id' => $pageId,
			'created_by' => $userId,
			'created_at' => $now,
			'updated_at' => $now,
		]);

		return self::binding((int) $session['id'], $fileKey);
	}

	/** @return array<string, array> wpisy mapy kluczowane „kind:uuid” */
	public static function nodes(int $bindingId): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . Tables::name('figjam_node_map') . ' WHERE binding_id = %d', $bindingId), ARRAY_A) ?: [];
		$out = [];

		foreach ($rows as $row) {
			$out[$row['kind'] . ':' . $row['object_uuid']] = $row;
		}

		return $out;
	}

	/** Mapuje obiekt na node; node przypisany wcześniej innemu obiektowi zostaje przepięty (pluginData na boardzie jest źródłem prawdy). */
	public static function upsert(int $projectId, int $bindingId, string $kind, string $uuid, string $nodeId, int $batchId): void
	{
		global $wpdb;

		$table = Tables::name('figjam_node_map');
		$now = current_time('mysql', true);
		$wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE binding_id = %d AND node_id = %s AND NOT (kind = %s AND object_uuid = %s)", $bindingId, $nodeId, $kind, $uuid));
		$current = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE binding_id = %d AND kind = %s AND object_uuid = %s", $bindingId, $kind, $uuid), ARRAY_A);

		if ($current) {
			$wpdb->update($table, ['node_id' => $nodeId, 'status' => 'active', 'last_batch_id' => $batchId, 'updated_at' => $now], ['id' => (int) $current['id']]);

			return;
		}

		$wpdb->insert($table, [
			'project_id' => $projectId,
			'binding_id' => $bindingId,
			'kind' => $kind,
			'object_uuid' => $uuid,
			'node_id' => $nodeId,
			'status' => 'active',
			'first_batch_id' => $batchId,
			'last_batch_id' => $batchId,
			'created_at' => $now,
			'updated_at' => $now,
		]);
	}

	public static function markMissing(int $bindingId, array $mapIds, int $batchId): void
	{
		global $wpdb;

		foreach ($mapIds as $id) {
			$wpdb->update(Tables::name('figjam_node_map'), ['status' => 'missing', 'last_batch_id' => $batchId, 'updated_at' => current_time('mysql', true)], ['id' => (int) $id, 'binding_id' => $bindingId]);
		}
	}
}
