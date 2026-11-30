<?php

namespace App\Brainstormer\Projects;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Auth\Roles;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Zapisy projektu i członkostwa. Każda metoda sama sprawdza uprawnienia (nie polega na widoku).
 * Edycja z optimistic lock: niezgodna wersja → konflikt 409, bez cichego nadpisania.
 */
class ProjectService
{
	public const NAME_MAX = 190;
	public const COMPANY_MAX = 190;
	public const INDUSTRY_MAX = 120;
	public const BRIEF_MAX = 20_000;

	/** @return array{name: string, company: string, industry: string, brief: string} */
	public static function sanitize(array $input): array
	{
		$data = [
			'name' => trim(sanitize_text_field((string) ($input['name'] ?? ''))),
			'company' => trim(sanitize_text_field((string) ($input['company'] ?? ''))),
			'industry' => trim(sanitize_text_field((string) ($input['industry'] ?? ''))),
			'brief' => trim(sanitize_textarea_field((string) ($input['brief'] ?? ''))),
		];

		if ($data['name'] === '') {
			throw new ValidationException('name_required', 'Podaj nazwę projektu.', 'name');
		}

		foreach (['name' => self::NAME_MAX, 'company' => self::COMPANY_MAX, 'industry' => self::INDUSTRY_MAX, 'brief' => self::BRIEF_MAX] as $field => $max) {
			if (mb_strlen($data[$field]) > $max) {
				throw new ValidationException($field . '_too_long', sprintf('Pole może mieć maksymalnie %d znaków.', $max), $field);
			}
		}

		return $data;
	}

	public static function create(int $userId, array $input): array
	{
		global $wpdb;

		if (! user_can($userId, Roles::CREATE_PROJECTS)) {
			throw new ValidationException('forbidden', 'Twoja rola nie pozwala tworzyć projektów.', null, 403);
		}

		$data = self::sanitize($input);
		$now = current_time('mysql', true);
		$uuid = wp_generate_uuid4();

		$wpdb->query('START TRANSACTION');

		$ok = $wpdb->insert(Tables::name('projects'), $data + [
			'uuid' => $uuid,
			'status' => 'active',
			'created_by' => $userId,
			'updated_by' => $userId,
			'created_at' => $now,
			'updated_at' => $now,
			'lock_version' => 1,
		]);
		$projectId = (int) $wpdb->insert_id;

		$ok = $ok && $wpdb->insert(Tables::name('project_members'), [
			'project_id' => $projectId,
			'user_id' => $userId,
			'role' => ProjectPolicy::MEMBER_OWNER,
			'created_at' => $now,
		]);

		if (! $ok) {
			$wpdb->query('ROLLBACK');
			throw new \RuntimeException('Nie udało się zapisać projektu.');
		}

		$wpdb->query('COMMIT');
		Activity::log($userId, 'project.create', 'project', $uuid, $projectId);

		return ProjectRepository::find($projectId);
	}

	public static function update(int $userId, array $project, array $input, int $lockVersion): array
	{
		global $wpdb;

		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do edycji tego projektu.', null, 403);
		}

		$data = self::sanitize($input);

		$updated = $wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('projects') . ' SET name = %s, company = %s, industry = %s, brief = %s, updated_by = %d, updated_at = %s, lock_version = lock_version + 1
			WHERE id = %d AND lock_version = %d',
			$data['name'], $data['company'], $data['industry'], $data['brief'], $userId, current_time('mysql', true), (int) $project['id'], $lockVersion
		));

		if ($updated !== 1) {
			throw new ValidationException('conflict', 'Projekt został w międzyczasie zmieniony przez inną osobę. Twoje zmiany nie zostały zapisane — porównaj je z aktualną wersją poniżej.', null, 409);
		}

		Activity::log($userId, 'project.update', 'project', $project['uuid'], (int) $project['id'], ['lock_version' => $lockVersion + 1]);

		return ProjectRepository::find((int) $project['id']);
	}

	public static function setStatus(int $userId, array $project, string $status): void
	{
		global $wpdb;

		if (! ProjectPolicy::canManageMembers($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Archiwizację wykonuje właściciel projektu lub administrator.', null, 403);
		}

		if (! in_array($status, ProjectRepository::STATUSES, true)) {
			throw new ValidationException('invalid_status', 'Niepoprawny status projektu.');
		}

		$wpdb->update(Tables::name('projects'), [
			'status' => $status,
			'updated_by' => $userId,
			'updated_at' => current_time('mysql', true),
			'lock_version' => (int) $project['lock_version'] + 1,
		], ['id' => (int) $project['id']]);

		Activity::log($userId, 'project.' . ($status === 'archived' ? 'archive' : 'restore'), 'project', $project['uuid'], (int) $project['id']);
	}

	/** Konta z dostępem do Brainstormer, które można dodać do projektu. */
	public static function candidateUsers(int $projectId): array
	{
		$memberIds = array_map('intval', array_column(ProjectRepository::members($projectId), 'user_id'));

		$users = get_users([
			'capability' => Roles::ACCESS,
			'exclude' => $memberIds,
			'orderby' => 'display_name',
			'fields' => ['ID', 'display_name', 'user_login'],
			'number' => 200,
		]);

		return array_map(fn ($u) => [
			'id' => (int) $u->ID,
			'label' => $u->display_name . ' (' . $u->user_login . ')',
			'can_edit' => user_can((int) $u->ID, Roles::EDIT_PROJECT),
		], $users);
	}

	public static function setMember(int $actorId, array $project, int $targetUserId, string $role): void
	{
		global $wpdb;

		$projectId = (int) $project['id'];

		if (! ProjectPolicy::canManageMembers($actorId, $projectId)) {
			throw new ValidationException('forbidden', 'Członkami zarządza właściciel projektu lub administrator.', null, 403);
		}

		if (! in_array($role, ProjectPolicy::memberRoles(), true)) {
			throw new ValidationException('invalid_role', 'Wybierz rolę: właściciel, edytor lub odczyt.', 'role');
		}

		$target = get_user_by('id', $targetUserId);

		if (! $target || ! user_can($target, Roles::ACCESS)) {
			throw new ValidationException('invalid_user', 'Wybrane konto nie ma dostępu do Brainstormer.', 'user_id');
		}

		if ($role !== ProjectPolicy::MEMBER_VIEWER && ! user_can($target, Roles::EDIT_PROJECT)) {
			throw new ValidationException('role_exceeds_capability', 'To konto ma rolę tylko do odczytu — można je dodać wyłącznie jako „Odczyt”.', 'role');
		}

		$current = ProjectPolicy::membership($targetUserId, $projectId);

		if ($current === ProjectPolicy::MEMBER_OWNER && $role !== ProjectPolicy::MEMBER_OWNER && self::ownerCount($projectId) <= 1) {
			throw new ValidationException('last_owner', 'Projekt musi mieć co najmniej jednego właściciela.', 'role');
		}

		if ($current === null) {
			$wpdb->insert(Tables::name('project_members'), [
				'project_id' => $projectId,
				'user_id' => $targetUserId,
				'role' => $role,
				'created_at' => current_time('mysql', true),
			]);
		} else {
			$wpdb->update(Tables::name('project_members'), ['role' => $role], ['project_id' => $projectId, 'user_id' => $targetUserId]);
		}

		self::touch($projectId, $actorId);
		Activity::log($actorId, $current === null ? 'member.add' : 'member.role', 'user', (string) $targetUserId, $projectId, ['role' => $role]);
	}

	public static function removeMember(int $actorId, array $project, int $targetUserId): void
	{
		global $wpdb;

		$projectId = (int) $project['id'];

		if (! ProjectPolicy::canManageMembers($actorId, $projectId)) {
			throw new ValidationException('forbidden', 'Członkami zarządza właściciel projektu lub administrator.', null, 403);
		}

		$current = ProjectPolicy::membership($targetUserId, $projectId);

		if ($current === null) {
			throw new ValidationException('not_member', 'To konto nie jest członkiem projektu.');
		}

		if ($current === ProjectPolicy::MEMBER_OWNER && self::ownerCount($projectId) <= 1) {
			throw new ValidationException('last_owner', 'Nie można usunąć ostatniego właściciela projektu.');
		}

		$wpdb->delete(Tables::name('project_members'), ['project_id' => $projectId, 'user_id' => $targetUserId]);

		self::touch($projectId, $actorId);
		Activity::log($actorId, 'member.remove', 'user', (string) $targetUserId, $projectId);
	}

	public static function touch(int $projectId, int $userId): void
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('projects') . ' SET updated_at = %s, updated_by = %d WHERE id = %d',
			current_time('mysql', true),
			$userId,
			$projectId
		));
	}

	private static function ownerCount(int $projectId): int
	{
		global $wpdb;

		return (int) $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM ' . Tables::name('project_members') . " WHERE project_id = %d AND role = 'owner'",
			$projectId
		));
	}
}
