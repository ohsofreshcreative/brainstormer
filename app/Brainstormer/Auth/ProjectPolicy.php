<?php

namespace App\Brainstormer\Auth;

use App\Brainstormer\Support\Tables;

/**
 * Dostęp do projektu = capability roli + członkostwo w projekcie.
 * Rola członkostwa nie podnosi uprawnień ponad capability (viewer jako „editor” nadal nie edytuje).
 */
class ProjectPolicy
{
	public const MEMBER_OWNER = 'owner';
	public const MEMBER_EDITOR = 'editor';
	public const MEMBER_VIEWER = 'viewer';

	public static function memberRoles(): array
	{
		return [self::MEMBER_OWNER, self::MEMBER_EDITOR, self::MEMBER_VIEWER];
	}

	public static function membership(int $userId, int $projectId): ?string
	{
		global $wpdb;

		if ($userId <= 0 || $projectId <= 0) {
			return null;
		}

		$role = $wpdb->get_var($wpdb->prepare(
			'SELECT role FROM ' . Tables::name('project_members') . ' WHERE project_id = %d AND user_id = %d',
			$projectId,
			$userId
		));

		return is_string($role) ? $role : null;
	}

	public static function canView(int $userId, int $projectId): bool
	{
		if (user_can($userId, Roles::MANAGE_PROJECTS)) {
			return self::exists($projectId);
		}

		return user_can($userId, Roles::READ_PROJECT) && self::membership($userId, $projectId) !== null;
	}

	public static function canEdit(int $userId, int $projectId): bool
	{
		if (user_can($userId, Roles::MANAGE_PROJECTS)) {
			return self::exists($projectId);
		}

		return user_can($userId, Roles::EDIT_PROJECT)
			&& in_array(self::membership($userId, $projectId), [self::MEMBER_OWNER, self::MEMBER_EDITOR], true);
	}

	public static function canManageMembers(int $userId, int $projectId): bool
	{
		if (user_can($userId, Roles::MANAGE_PROJECTS)) {
			return self::exists($projectId);
		}

		return user_can($userId, Roles::EDIT_PROJECT) && self::membership($userId, $projectId) === self::MEMBER_OWNER;
	}

	private static function exists(int $projectId): bool
	{
		global $wpdb;

		return $projectId > 0 && (bool) $wpdb->get_var($wpdb->prepare(
			'SELECT 1 FROM ' . Tables::name('projects') . ' WHERE id = %d',
			$projectId
		));
	}
}
