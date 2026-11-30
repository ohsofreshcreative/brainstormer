<?php

namespace App\Brainstormer\Auth;

/**
 * Role i capabilities Brainstormer. Synchronizacja jest idempotentna (wywołuje ją migrator).
 */
class Roles
{
	public const ACCESS = 'bstorm_access';
	public const READ_PROJECT = 'bstorm_read_project';
	public const EDIT_PROJECT = 'bstorm_edit_project';
	public const CREATE_PROJECTS = 'bstorm_create_projects';
	public const MANAGE_PROJECTS = 'bstorm_manage_projects';
	public const MANAGE_PROGRESS = 'bstorm_manage_progress';

	public const ADMIN = 'bstorm_admin';
	public const STRATEGIST = 'bstorm_strategist';
	public const VIEWER = 'bstorm_viewer';

	/** @return array<string, array{label: string, caps: string[]}> */
	public static function definitions(): array
	{
		return [
			self::ADMIN => [
				'label' => 'Brainstormer — administrator',
				'caps' => [self::ACCESS, self::READ_PROJECT, self::EDIT_PROJECT, self::CREATE_PROJECTS, self::MANAGE_PROJECTS, self::MANAGE_PROGRESS],
			],
			self::STRATEGIST => [
				'label' => 'Brainstormer — strateg',
				'caps' => [self::ACCESS, self::READ_PROJECT, self::EDIT_PROJECT, self::CREATE_PROJECTS],
			],
			self::VIEWER => [
				'label' => 'Brainstormer — odczyt',
				'caps' => [self::ACCESS, self::READ_PROJECT],
			],
		];
	}

	public static function sync(): void
	{
		foreach (self::definitions() as $slug => $definition) {
			$caps = array_fill_keys(array_merge(['read'], $definition['caps']), true);
			$role = get_role($slug);

			if (! $role) {
				add_role($slug, $definition['label'], $caps);
				continue;
			}

			foreach (self::allCaps() as $cap) {
				if (isset($caps[$cap])) {
					$role->add_cap($cap);
				} else {
					$role->remove_cap($cap);
				}
			}
		}

		$administrator = get_role('administrator');

		if ($administrator) {
			foreach (self::allCaps() as $cap) {
				$administrator->add_cap($cap);
			}
		}
	}

	/** @return string[] */
	public static function allCaps(): array
	{
		return [self::ACCESS, self::READ_PROJECT, self::EDIT_PROJECT, self::CREATE_PROJECTS, self::MANAGE_PROJECTS, self::MANAGE_PROGRESS];
	}
}
