<?php

namespace App\Brainstormer\Support;

/**
 * Rejestr audytu: kto / co / kiedy + identyfikatory. Bez treści dokumentów i danych osobowych.
 */
class Activity
{
	public static function log(int $userId, string $action, string $objectType, ?string $objectId, ?int $projectId = null, array $meta = []): void
	{
		global $wpdb;

		$wpdb->insert(Tables::name('activity_events'), [
			'project_id' => $projectId,
			'user_id' => $userId,
			'action' => $action,
			'object_type' => $objectType,
			'object_id' => $objectId,
			'meta' => $meta ? wp_json_encode($meta) : null,
			'created_at' => current_time('mysql', true),
		], ['%d', '%d', '%s', '%s', '%s', '%s', '%s']); // jawne formaty: WP mapuje globalnie object_id na %d (UUID byłby ucięty)
	}

	/** @return array<int, array{action: string, object_type: string, user_id: string, created_at: string}> */
	public static function recentForProject(int $projectId, int $limit = 10): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT action, object_type, user_id, created_at FROM ' . Tables::name('activity_events') . ' WHERE project_id = %d ORDER BY id DESC LIMIT %d',
			$projectId,
			$limit
		), ARRAY_A) ?: [];
	}
}
