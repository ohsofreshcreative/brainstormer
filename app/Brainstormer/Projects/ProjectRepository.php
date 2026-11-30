<?php

namespace App\Brainstormer\Projects;

use App\Brainstormer\Auth\Roles;
use App\Brainstormer\Support\Tables;

/**
 * Odczyt projektów. Widoczność: manage_projects → wszystkie, inaczej read_project + członkostwo.
 */
class ProjectRepository
{
	public const STATUSES = ['active', 'archived'];

	/**
	 * @param array{q?: string, status?: string, industry?: string} $filters
	 */
	/** Lista widocznych projektów; $limit/$offset = stronicowanie (Paging), domyślnie pierwsze 200 dla wyborów projektu. */
	public static function visibleTo(int $userId, array $filters = [], int $limit = 200, int $offset = 0): array
	{
		global $wpdb;

		$scope = self::visibleScope($userId, $filters);

		if ($scope === null) {
			return [];
		}

		[$join, $where, $params] = $scope;
		$members = Tables::name('project_members');
		$sources = Tables::name('sources');
		$sql = "SELECT p.id, p.uuid, p.name, p.company, p.industry, p.status, p.updated_at,
				(SELECT COUNT(*) FROM {$members} m WHERE m.project_id = p.id) AS members_count,
				(SELECT COUNT(*) FROM {$sources} s WHERE s.project_id = p.id AND s.status = 'active') AS sources_count
			FROM " . Tables::name('projects') . " p {$join}
			WHERE {$where}
			ORDER BY p.updated_at DESC, p.id DESC
			LIMIT %d OFFSET %d";

		return $wpdb->get_results($wpdb->prepare($sql, [...$params, max(1, $limit), max(0, $offset)]), ARRAY_A) ?: [];
	}

	public static function countVisible(int $userId, array $filters = []): int
	{
		global $wpdb;

		$scope = self::visibleScope($userId, $filters);

		if ($scope === null) {
			return 0;
		}

		[$join, $where, $params] = $scope;
		$sql = 'SELECT COUNT(*) FROM ' . Tables::name('projects') . " p {$join} WHERE {$where}";

		return (int) $wpdb->get_var($params ? $wpdb->prepare($sql, $params) : $sql);
	}

	/** @return array{0: string, 1: string, 2: array}|null JOIN członkostwa, warunek WHERE i parametry; null = brak dostępu */
	private static function visibleScope(int $userId, array $filters): ?array
	{
		global $wpdb;

		$members = Tables::name('project_members');
		$manageAll = user_can($userId, Roles::MANAGE_PROJECTS);

		if (! $manageAll && ! user_can($userId, Roles::READ_PROJECT)) {
			return null;
		}

		$where = ['1=1'];
		$params = [];

		$status = $filters['status'] ?? 'active';

		if (in_array($status, self::STATUSES, true)) {
			$where[] = 'p.status = %s';
			$params[] = $status;
		}

		if (($filters['industry'] ?? '') !== '') {
			$where[] = 'p.industry = %s';
			$params[] = $filters['industry'];
		}

		if (($filters['q'] ?? '') !== '') {
			$like = '%' . $wpdb->esc_like($filters['q']) . '%';
			$where[] = '(p.name LIKE %s OR p.company LIKE %s)';
			array_push($params, $like, $like);
		}

		$join = '';

		if (! $manageAll) {
			$join = "INNER JOIN {$members} mine ON mine.project_id = p.id AND mine.user_id = %d";
			array_unshift($params, $userId);
		}

		return [$join, implode(' AND ', $where), $params];
	}

	/** Branże z projektów widocznych dla użytkownika (do filtra). */
	public static function industriesFor(int $userId): array
	{
		$all = array_merge(
			self::visibleTo($userId, ['status' => 'active']),
			self::visibleTo($userId, ['status' => 'archived'])
		);
		$industries = array_unique(array_filter(array_column($all, 'industry')));
		sort($industries, SORT_NATURAL | SORT_FLAG_CASE);

		return $industries;
	}

	public static function findByUuid(string $uuid): ?array
	{
		global $wpdb;

		if (! wp_is_uuid($uuid)) {
			return null;
		}

		return $wpdb->get_row($wpdb->prepare(
			'SELECT * FROM ' . Tables::name('projects') . ' WHERE uuid = %s',
			$uuid
		), ARRAY_A) ?: null;
	}

	public static function find(int $id): ?array
	{
		global $wpdb;

		return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Tables::name('projects') . ' WHERE id = %d', $id), ARRAY_A) ?: null;
	}

	/** @return array<int, array{user_id: string, role: string, display_name: string, user_login: string}> */
	public static function members(int $projectId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT m.user_id, m.role, m.created_at, u.display_name, u.user_login FROM ' . Tables::name('project_members') . " m
			INNER JOIN {$wpdb->users} u ON u.ID = m.user_id
			WHERE m.project_id = %d
			ORDER BY FIELD(m.role, 'owner', 'editor', 'viewer'), u.display_name",
			$projectId
		), ARRAY_A) ?: [];
	}
}
