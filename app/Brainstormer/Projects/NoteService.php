<?php

namespace App\Brainstormer\Projects;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Notatki projektu (ręczne źródło wiedzy, także uzupełnienie materiałów bez OCR).
 * Usunięcie jest miękkie (deleted_at) — treść znika z widoków, audyt zostaje.
 */
class NoteService
{
	public const TITLE_MAX = 190;
	public const BODY_MAX = 50_000;

	public static function forProject(int $projectId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT n.*, u.display_name AS author FROM ' . Tables::name('project_notes') . " n
			LEFT JOIN {$wpdb->users} u ON u.ID = n.updated_by
			WHERE n.project_id = %d AND n.deleted_at IS NULL ORDER BY n.updated_at DESC, n.id DESC",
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
			'SELECT * FROM ' . Tables::name('project_notes') . ' WHERE project_id = %d AND uuid = %s AND deleted_at IS NULL',
			$projectId,
			$uuid
		), ARRAY_A) ?: null;
	}

	public static function create(int $userId, array $project, array $input): array
	{
		global $wpdb;

		self::authorize($userId, $project);
		$data = self::sanitize($input);
		$now = current_time('mysql', true);
		$uuid = wp_generate_uuid4();

		$wpdb->insert(Tables::name('project_notes'), $data + [
			'uuid' => $uuid,
			'project_id' => (int) $project['id'],
			'created_by' => $userId,
			'updated_by' => $userId,
			'created_at' => $now,
			'updated_at' => $now,
			'lock_version' => 1,
		]);

		ProjectService::touch((int) $project['id'], $userId);
		Activity::log($userId, 'note.create', 'note', $uuid, (int) $project['id']);

		return self::find((int) $project['id'], $uuid);
	}

	public static function update(int $userId, array $project, array $note, array $input, int $lockVersion): void
	{
		global $wpdb;

		self::authorize($userId, $project);
		$data = self::sanitize($input);

		$updated = $wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('project_notes') . ' SET title = %s, body = %s, updated_by = %d, updated_at = %s, lock_version = lock_version + 1
			WHERE id = %d AND project_id = %d AND lock_version = %d AND deleted_at IS NULL',
			$data['title'], $data['body'], $userId, current_time('mysql', true), (int) $note['id'], (int) $project['id'], $lockVersion
		));

		if ($updated !== 1) {
			throw new ValidationException('conflict', 'Notatka została zmieniona przez inną osobę. Twoja wersja nie została zapisana — skopiuj ją i porównaj z aktualną.', null, 409);
		}

		ProjectService::touch((int) $project['id'], $userId);
		Activity::log($userId, 'note.update', 'note', $note['uuid'], (int) $project['id']);
	}

	public static function delete(int $userId, array $project, array $note): void
	{
		global $wpdb;

		self::authorize($userId, $project);

		if (\App\Brainstormer\Knowledge\SourceRefs::noteUsage((int) $project['id'], (int) $note['id']) > 0) {
			throw new ValidationException('note_in_use', 'Notatka jest źródłem wpisów wiedzy — nie można jej usunąć (historia rewizji musi pozostać kompletna).', null, 409);
		}

		$wpdb->update(Tables::name('project_notes'), ['deleted_at' => current_time('mysql', true), 'updated_by' => $userId], [
			'id' => (int) $note['id'],
			'project_id' => (int) $project['id'],
		]);

		Activity::log($userId, 'note.delete', 'note', $note['uuid'], (int) $project['id']);
	}

	private static function authorize(int $userId, array $project): void
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do edycji notatek tego projektu.', null, 403);
		}
	}

	/** @return array{title: string, body: string} */
	private static function sanitize(array $input): array
	{
		$data = [
			'title' => trim(sanitize_text_field((string) ($input['title'] ?? ''))),
			'body' => trim(sanitize_textarea_field((string) ($input['body'] ?? ''))),
		];

		if ($data['title'] === '') {
			throw new ValidationException('title_required', 'Podaj tytuł notatki.', 'title');
		}

		if ($data['body'] === '') {
			throw new ValidationException('body_required', 'Notatka nie może być pusta.', 'body');
		}

		if (mb_strlen($data['title']) > self::TITLE_MAX || mb_strlen($data['body']) > self::BODY_MAX) {
			throw new ValidationException('too_long', sprintf('Tytuł do %d, treść do %d znaków.', self::TITLE_MAX, self::BODY_MAX), 'body');
		}

		return $data;
	}
}
