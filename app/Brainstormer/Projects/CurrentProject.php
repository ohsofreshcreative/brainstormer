<?php

namespace App\Brainstormer\Projects;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Support\Config;

/**
 * Projekt wybrany w sidebarze — zapamiętany per użytkownik (user meta, ostatnio otwarty projekt).
 * Dostęp sprawdzany przy każdym odczycie: po cofnięciu członkostwa wybór znika.
 */
final class CurrentProject
{
	private const META = 'bstorm_current_project';

	public static function remember(int $userId, array $project): void
	{
		if (get_user_meta($userId, self::META, true) !== $project['uuid']) {
			update_user_meta($userId, self::META, $project['uuid']);
		}
	}

	public static function get(int $userId): ?array
	{
		$uuid = (string) get_user_meta($userId, self::META, true);
		$project = $uuid !== '' ? ProjectRepository::findByUuid($uuid) : null;

		if (! $project || ! ProjectPolicy::canView($userId, (int) $project['id'])) {
			return null;
		}

		return $project;
	}

	public static function base(array $project): string
	{
		return Config::url('projekty/' . $project['uuid']);
	}
}
