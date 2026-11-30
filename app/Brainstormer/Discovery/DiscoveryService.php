<?php

namespace App\Brainstormer\Discovery;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Knowledge\Catalog as KnowledgeCatalog;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Sesje Discovery, sekcje i pytania (DISCOVERY_SCHEMA.md).
 *
 * - Pytanie ma stabilny UUID; zmiana treści/kategorii/notatki tworzy nową wersję (discovery_question_versions).
 * - Każda zmiana zestawu (pytania, kolejność, wybór, sekcje) podbija `set_version` sesji pod blokadą wiersza sesji.
 *   Zatwierdzenie dotyczy konkretnej `set_version`; zmiana po zatwierdzeniu wraca sesję do szkicu.
 * - Konflikty: metadane sesji i pytanie — optimistic locking (`lock_version`); operacje na zestawie przyjmują
 *   oczekiwaną `set_version` (409 przy rozbieżności, nic nie zostaje zmienione).
 */
class DiscoveryService
{
	/*--- Odczyt ---*/

	public static function forProject(int $projectId): array
	{
		global $wpdb;

		$q = Tables::name('discovery_questions');
		$a = Tables::name('discovery_answers');

		return $wpdb->get_results($wpdb->prepare(
			'SELECT s.*, u.display_name AS author,
				(SELECT COUNT(*) FROM ' . $q . " q WHERE q.session_id = s.id AND q.status = 'active') AS question_count,
				(SELECT COUNT(*) FROM " . $q . " q WHERE q.session_id = s.id AND q.status = 'active' AND q.selected = 1) AS selected_count,
				(SELECT COUNT(*) FROM " . $q . ' q JOIN ' . $a . " x ON x.question_id = q.id AND x.version_no = (SELECT MAX(y.version_no) FROM {$a} y WHERE y.question_id = q.id)
					WHERE q.session_id = s.id AND q.status = 'active' AND x.state <> 'empty') AS answered_count
			FROM " . Tables::name('discovery_sessions') . " s LEFT JOIN {$wpdb->users} u ON u.ID = s.updated_by
			WHERE s.project_id = %d AND s.deleted_at IS NULL ORDER BY s.updated_at DESC, s.id DESC",
			$projectId
		), ARRAY_A) ?: [];
	}

	public static function find(int $projectId, string $uuid): ?array
	{
		global $wpdb;

		if (! wp_is_uuid($uuid)) {
			return null;
		}

		$row = $wpdb->get_row($wpdb->prepare(
			'SELECT s.*, src.uuid AS source_session_uuid, src.title AS source_session_title, au.display_name AS approved_by_name
			FROM ' . Tables::name('discovery_sessions') . ' s
			LEFT JOIN ' . Tables::name('discovery_sessions') . " src ON src.id = s.source_session_id AND src.project_id = s.project_id
			LEFT JOIN {$wpdb->users} au ON au.ID = s.approved_by
			WHERE s.project_id = %d AND s.uuid = %s AND s.deleted_at IS NULL",
			$projectId,
			$uuid
		), ARRAY_A);

		return $row ? self::decorate($row) : null;
	}

	public static function findById(int $projectId, int $id): ?array
	{
		global $wpdb;

		$uuid = $wpdb->get_var($wpdb->prepare('SELECT uuid FROM ' . Tables::name('discovery_sessions') . ' WHERE id = %d AND project_id = %d', $id, $projectId));

		return $uuid ? self::find($projectId, $uuid) : null;
	}

	public static function sections(int $sessionId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT * FROM ' . Tables::name('discovery_sections') . ' WHERE session_id = %d AND deleted_at IS NULL ORDER BY position, id',
			$sessionId
		), ARRAY_A) ?: [];
	}

	/** Pytania sesji (kolejność: sekcja wg pozycji, „bez sekcji” na końcu, pozycja) z bieżącą odpowiedzią. */
	public static function questions(int $sessionId, string $status = 'active'): array
	{
		global $wpdb;

		$a = Tables::name('discovery_answers');
		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT q.*, sec.uuid AS section_uuid, sec.title AS section_title, sec.position AS section_position,
				x.uuid AS answer_uuid, x.version_no AS answer_version, x.state AS answer_state, x.text AS answer_text, x.source AS answer_source,
				x.source_note AS answer_source_note, x.question_version AS answer_question_version, x.created_at AS answer_at, au.display_name AS answer_author,
				p.uuid AS proposal_uuid
			FROM ' . Tables::name('discovery_questions') . ' q
			LEFT JOIN ' . Tables::name('discovery_sections') . " sec ON sec.id = q.section_id AND sec.deleted_at IS NULL
			LEFT JOIN {$a} x ON x.question_id = q.id AND x.version_no = (SELECT MAX(y.version_no) FROM {$a} y WHERE y.question_id = q.id)
			LEFT JOIN {$wpdb->users} au ON au.ID = x.created_by
			LEFT JOIN " . Tables::name('generation_proposals') . ' p ON p.id = q.proposal_id AND p.project_id = q.project_id
			WHERE q.session_id = %d AND q.status = %s
			ORDER BY sec.id IS NULL, sec.position, q.position, q.id',
			$sessionId,
			$status
		), ARRAY_A) ?: [];

		foreach ($rows as &$row) {
			$row['answer_state'] ??= 'empty';
			$row['answer_version'] = (int) ($row['answer_version'] ?? 0);
		}

		return $rows;
	}

	public static function findQuestion(int $projectId, int $sessionId, string $uuid, bool $withDeleted = false): ?array
	{
		if (! wp_is_uuid($uuid)) {
			return null;
		}

		foreach ($withDeleted ? ['active', 'deleted'] : ['active'] as $status) {
			foreach (self::questions($sessionId, $status) as $q) {
				if ($q['uuid'] === $uuid && (int) $q['project_id'] === $projectId) {
					return $q;
				}
			}
		}

		return null;
	}

	public static function questionVersions(int $projectId, int $questionId): array
	{
		global $wpdb;

		return $wpdb->get_results($wpdb->prepare(
			'SELECT v.*, u.display_name AS author FROM ' . Tables::name('discovery_question_versions') . " v
			LEFT JOIN {$wpdb->users} u ON u.ID = v.created_by
			WHERE v.question_id = %d AND v.project_id = %d ORDER BY v.version_no DESC",
			$questionId,
			$projectId
		), ARRAY_A) ?: [];
	}

	/** UUID sesji, do której należy pytanie (np. link z zastosowanej propozycji AI). */
	public static function sessionOfQuestion(int $projectId, string $questionUuid): ?string
	{
		global $wpdb;

		return $wpdb->get_var($wpdb->prepare(
			'SELECT s.uuid FROM ' . Tables::name('discovery_questions') . ' q JOIN ' . Tables::name('discovery_sessions') . ' s ON s.id = q.session_id AND s.project_id = q.project_id
			WHERE q.project_id = %d AND q.uuid = %s AND s.deleted_at IS NULL',
			$projectId,
			$questionUuid
		)) ?: null;
	}

	/** Oczekujące propozycje AI przypięte do sesji (target_id = UUID sesji). */
	public static function pendingProposals(int $projectId, string $sessionUuid): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT uuid, payload, mode, flags FROM ' . Tables::name('generation_proposals') . "
			WHERE project_id = %d AND target_type = 'discovery_question' AND target_id = %s AND status = 'pending' ORDER BY run_id DESC, position LIMIT 50",
			$projectId,
			$sessionUuid
		), ARRAY_A) ?: [];

		foreach ($rows as &$row) {
			$row['payload_data'] = json_decode((string) $row['payload'], true) ?: [];
		}

		return $rows;
	}

	/*--- Sesja ---*/

	public static function create(int $userId, array $project, array $input): array
	{
		global $wpdb;

		self::authorize($userId, $project);
		$data = self::sessionData($input);
		$uuid = wp_generate_uuid4();
		$now = current_time('mysql', true);

		$wpdb->insert(Tables::name('discovery_sessions'), $data + [
			'uuid' => $uuid,
			'project_id' => (int) $project['id'],
			'status' => 'draft',
			'set_version' => 1,
			'lock_version' => 1,
			'created_by' => $userId,
			'updated_by' => $userId,
			'created_at' => $now,
			'updated_at' => $now,
		]);

		ProjectService::touch((int) $project['id'], $userId);
		Activity::log($userId, 'discovery.session_create', 'discovery_session', $uuid, (int) $project['id']);

		return self::find((int) $project['id'], $uuid);
	}

	public static function update(int $userId, array $project, array $session, array $input, int $lockVersion): void
	{
		global $wpdb;

		self::authorize($userId, $project);
		$data = self::sessionData($input);
		$sets = [];

		foreach ($data as $column => $value) {
			$sets[] = $wpdb->prepare("{$column} = %s", $value);
		}

		$updated = $wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('discovery_sessions') . ' SET ' . implode(', ', $sets) . ', updated_by = %d, updated_at = %s, lock_version = lock_version + 1
			WHERE id = %d AND project_id = %d AND lock_version = %d AND deleted_at IS NULL',
			$userId, current_time('mysql', true), (int) $session['id'], (int) $project['id'], $lockVersion
		));

		if ($updated !== 1) {
			throw new ValidationException('conflict', 'Dane sesji zmieniła w międzyczasie inna osoba. Twoja wersja nie została zapisana — porównaj ją z aktualną poniżej i zapisz ponownie.', null, 409);
		}

		Activity::log($userId, 'discovery.session_update', 'discovery_session', $session['uuid'], (int) $project['id']);
	}

	/** Zatwierdza zestaw pytań w wersji, którą użytkownik widział (`expectedSet`). */
	public static function approveSet(int $userId, array $project, array $session, int $expectedSet): void
	{
		self::withSession($userId, $project, $session, $expectedSet, function (array $locked) use ($userId) {
			global $wpdb;

			$selected = (int) $wpdb->get_var($wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Tables::name('discovery_questions') . " WHERE session_id = %d AND status = 'active' AND selected = 1",
				(int) $locked['id']
			));

			if ($selected === 0) {
				throw new ValidationException('set_empty', 'Zestaw nie zawiera żadnego wybranego pytania — zaznacz pytania „w zestawie” przed zatwierdzeniem.', null, 422);
			}

			$wpdb->update(Tables::name('discovery_sessions'), [
				'status' => 'approved',
				'approved_set_version' => (int) $locked['set_version'],
				'approved_by' => $userId,
				'approved_at' => current_time('mysql', true),
				'updated_by' => $userId,
				'updated_at' => current_time('mysql', true),
			], ['id' => (int) $locked['id']]);

			return ['bump' => false, 'meta' => ['set_version' => (int) $locked['set_version'], 'questions' => $selected]];
		}, 'discovery.set_approve');
	}

	/** Warsztat zakończony / wznowiony. Zakończenie wymaga zatwierdzonego zestawu; nie wymusza odpowiedzi. */
	public static function setCompleted(int $userId, array $project, array $session, bool $completed): void
	{
		self::withSession($userId, $project, $session, null, function (array $locked) use ($completed, $userId) {
			global $wpdb;

			if ($completed && $locked['status'] !== 'approved') {
				throw new ValidationException('set_not_approved', 'Zakończyć można warsztat z zatwierdzonym zestawem pytań.', null, 409);
			}

			if (! $completed && $locked['status'] !== 'completed') {
				throw new ValidationException('not_completed', 'Warsztat nie jest oznaczony jako zakończony.', null, 409);
			}

			$wpdb->update(Tables::name('discovery_sessions'), ['status' => $completed ? 'completed' : 'approved', 'updated_by' => $userId, 'updated_at' => current_time('mysql', true)], ['id' => (int) $locked['id']]);

			return ['bump' => false];
		}, $completed ? 'discovery.session_complete' : 'discovery.session_reopen');
	}

	/** Usunięcie sesji (miękkie). Snapshoty eksportu i odpowiedzi zostają w bazie dla audytu. */
	public static function delete(int $userId, array $project, array $session): void
	{
		global $wpdb;

		self::authorize($userId, $project);
		$wpdb->update(Tables::name('discovery_sessions'), ['deleted_at' => current_time('mysql', true), 'updated_by' => $userId], ['id' => (int) $session['id'], 'project_id' => (int) $project['id']]);
		Activity::log($userId, 'discovery.session_delete', 'discovery_session', $session['uuid'], (int) $project['id']);
	}

	/*--- Sekcje ---*/

	public static function addSection(int $userId, array $project, array $session, string $title, int $expectedSet): string
	{
		$title = self::title($title, 'section_title', 'Podaj nazwę sekcji.');

		return self::withSession($userId, $project, $session, $expectedSet, function (array $locked) use ($title) {
			global $wpdb;

			$count = count(self::sections((int) $locked['id']));

			if ($count >= Catalog::MAX_SECTIONS) {
				throw new ValidationException('too_many_sections', sprintf('Sesja może mieć do %d sekcji.', Catalog::MAX_SECTIONS), 'section_title', 422);
			}

			$uuid = wp_generate_uuid4();
			$wpdb->insert(Tables::name('discovery_sections'), [
				'uuid' => $uuid,
				'project_id' => (int) $locked['project_id'],
				'session_id' => (int) $locked['id'],
				'title' => $title,
				'position' => self::nextPosition('discovery_sections', 'session_id = ' . (int) $locked['id'] . ' AND deleted_at IS NULL'),
				'created_at' => current_time('mysql', true),
			]);

			return ['bump' => true, 'meta' => ['section' => $uuid], 'result' => $uuid];
		}, 'discovery.section_add');
	}

	public static function renameSection(int $userId, array $project, array $session, string $sectionUuid, string $title, int $expectedSet): void
	{
		$title = self::title($title, 'section_title', 'Podaj nazwę sekcji.');

		self::withSession($userId, $project, $session, $expectedSet, function (array $locked) use ($sectionUuid, $title) {
			global $wpdb;

			$section = self::section((int) $locked['id'], $sectionUuid);
			$wpdb->update(Tables::name('discovery_sections'), ['title' => $title], ['id' => (int) $section['id']]);

			return ['bump' => true, 'meta' => ['section' => $sectionUuid]];
		}, 'discovery.section_rename');
	}

	public static function moveSection(int $userId, array $project, array $session, string $sectionUuid, string $direction, int $expectedSet): void
	{
		self::withSession($userId, $project, $session, $expectedSet, function (array $locked) use ($sectionUuid, $direction) {
			$sections = self::sections((int) $locked['id']);
			$index = array_search($sectionUuid, array_column($sections, 'uuid'), true);

			if ($index === false) {
				throw new ValidationException('section_invalid', 'Sekcja nie istnieje w tej sesji.', null, 404);
			}

			self::swap('discovery_sections', $sections, (int) $index, $direction);

			return ['bump' => true, 'meta' => ['section' => $sectionUuid, 'direction' => $direction]];
		}, 'discovery.section_move');
	}

	/** Usunięcie sekcji przenosi jej pytania na koniec listy „bez sekcji” — pytania i odpowiedzi nie giną. */
	public static function deleteSection(int $userId, array $project, array $session, string $sectionUuid, int $expectedSet): void
	{
		self::withSession($userId, $project, $session, $expectedSet, function (array $locked) use ($sectionUuid) {
			global $wpdb;

			$section = self::section((int) $locked['id'], $sectionUuid);
			$questions = Tables::name('discovery_questions');
			$position = self::nextPosition('discovery_questions', 'session_id = ' . (int) $locked['id'] . ' AND section_id IS NULL');
			$ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$questions} WHERE session_id = %d AND section_id = %d ORDER BY position, id", (int) $locked['id'], (int) $section['id']));

			foreach ($ids as $id) {
				$wpdb->update($questions, ['section_id' => null, 'position' => $position++], ['id' => (int) $id]);
			}

			$wpdb->update(Tables::name('discovery_sections'), ['deleted_at' => current_time('mysql', true)], ['id' => (int) $section['id']]);

			return ['bump' => true, 'meta' => ['section' => $sectionUuid, 'moved_questions' => count($ids)]];
		}, 'discovery.section_delete');
	}

	/*--- Pytania ---*/

	/**
	 * @param array{text?: string, help?: string, category?: string, section?: string} $input
	 */
	public static function addQuestion(int $userId, array $project, array $session, array $input, string $origin = 'manual', ?int $proposalId = null, ?int $expectedSet = null): string
	{
		$data = self::questionData($input);

		return self::withSession($userId, $project, $session, $expectedSet, function (array $locked) use ($userId, $data, $input, $origin, $proposalId) {
			global $wpdb;

			$sessionId = (int) $locked['id'];
			$count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Tables::name('discovery_questions') . " WHERE session_id = %d AND status = 'active'", $sessionId));

			if ($count >= Catalog::MAX_QUESTIONS) {
				throw new ValidationException('too_many_questions', sprintf('Sesja może mieć do %d pytań.', Catalog::MAX_QUESTIONS), 'text', 422);
			}

			$sectionId = self::sectionId($sessionId, (string) ($input['section'] ?? ''));
			$uuid = wp_generate_uuid4();
			$now = current_time('mysql', true);

			$wpdb->insert(Tables::name('discovery_questions'), $data + [
				'uuid' => $uuid,
				'project_id' => (int) $locked['project_id'],
				'session_id' => $sessionId,
				'section_id' => $sectionId,
				'position' => self::nextPosition('discovery_questions', 'session_id = ' . $sessionId . ' AND section_id ' . ($sectionId ? '= ' . $sectionId : 'IS NULL')),
				'origin' => $origin,
				'proposal_id' => $proposalId,
				'selected' => 1,
				'version' => 1,
				'lock_version' => 1,
				'status' => 'active',
				'created_by' => $userId,
				'updated_by' => $userId,
				'created_at' => $now,
				'updated_at' => $now,
			]);

			self::insertVersion((int) $locked['project_id'], (int) $wpdb->insert_id, 1, $data, $userId, Catalog::ORIGINS[$origin] ?? $origin);

			return ['bump' => true, 'meta' => ['question' => $uuid, 'origin' => $origin], 'result' => $uuid];
		}, 'discovery.question_add');
	}

	/** Edycja treści/kategorii/notatki tworzy nową wersję; zmiana sekcji przenosi pytanie na koniec sekcji. */
	public static function updateQuestion(int $userId, array $project, array $session, array $question, array $input, int $lockVersion): array
	{
		$data = self::questionData($input);
		$note = mb_substr(trim(sanitize_text_field((string) ($input['change_note'] ?? ''))), 0, 255);

		return self::withSession($userId, $project, $session, null, function (array $locked) use ($userId, $question, $data, $input, $lockVersion, $note) {
			global $wpdb;

			$table = Tables::name('discovery_questions');
			$current = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d AND session_id = %d AND status = 'active' FOR UPDATE", (int) $question['id'], (int) $locked['id']), ARRAY_A);

			if (! $current || (int) $current['lock_version'] !== $lockVersion) {
				throw new ValidationException('conflict', 'Pytanie zmieniła w międzyczasie inna osoba. Twoja wersja nie została zapisana — porównaj ją z aktualną poniżej.', null, 409);
			}

			$sectionId = self::sectionId((int) $locked['id'], (string) ($input['section'] ?? ''));
			$contentChanged = $data['text'] !== $current['text'] || $data['help'] !== (string) $current['help'] || $data['category'] !== $current['category'];
			$sectionChanged = $sectionId !== ($current['section_id'] === null ? null : (int) $current['section_id']);

			if (! $contentChanged && ! $sectionChanged) {
				return ['bump' => false, 'skip_log' => true, 'result' => ['version' => (int) $current['version'], 'changed' => false]];
			}

			$version = (int) $current['version'] + ($contentChanged ? 1 : 0);
			$fields = $data + ['version' => $version, 'updated_by' => $userId, 'updated_at' => current_time('mysql', true), 'lock_version' => (int) $current['lock_version'] + 1];

			if ($sectionChanged) {
				$fields['section_id'] = $sectionId;
				$fields['position'] = self::nextPosition('discovery_questions', 'session_id = ' . (int) $locked['id'] . ' AND section_id ' . ($sectionId ? '= ' . $sectionId : 'IS NULL'));
			}

			$wpdb->update($table, $fields, ['id' => (int) $current['id']]);

			if ($contentChanged) {
				self::insertVersion((int) $locked['project_id'], (int) $current['id'], $version, $data, $userId, $note !== '' ? $note : null);
			}

			return ['bump' => true, 'meta' => ['question' => $current['uuid'], 'version' => $version, 'moved' => $sectionChanged], 'result' => ['version' => $version, 'changed' => true]];
		}, 'discovery.question_update');
	}

	/** Usunięcie pytania jest miękkie (status deleted): odpowiedzi i historia zostają, można je przywrócić. */
	public static function setQuestionStatus(int $userId, array $project, array $session, array $question, bool $active, int $expectedSet): void
	{
		self::withSession($userId, $project, $session, $expectedSet, function (array $locked) use ($question, $active, $userId) {
			global $wpdb;

			$fields = ['status' => $active ? 'active' : 'deleted', 'updated_by' => $userId, 'updated_at' => current_time('mysql', true), 'lock_version' => (int) $question['lock_version'] + 1];

			if ($active) {
				$sectionId = $question['section_id'] !== null && self::sectionExists((int) $locked['id'], (int) $question['section_id']) ? (int) $question['section_id'] : null;
				$fields['section_id'] = $sectionId;
				$fields['position'] = self::nextPosition('discovery_questions', 'session_id = ' . (int) $locked['id'] . ' AND section_id ' . ($sectionId ? '= ' . $sectionId : 'IS NULL'));
			}

			$wpdb->update(Tables::name('discovery_questions'), $fields, ['id' => (int) $question['id'], 'session_id' => (int) $locked['id']]);

			return ['bump' => true, 'meta' => ['question' => $question['uuid']]];
		}, $active ? 'discovery.question_restore' : 'discovery.question_delete');
	}

	public static function setSelected(int $userId, array $project, array $session, array $question, bool $selected, int $expectedSet): void
	{
		self::withSession($userId, $project, $session, $expectedSet, function (array $locked) use ($question, $selected) {
			global $wpdb;

			$wpdb->update(Tables::name('discovery_questions'), ['selected' => $selected ? 1 : 0], ['id' => (int) $question['id'], 'session_id' => (int) $locked['id']]);

			return ['bump' => true, 'meta' => ['question' => $question['uuid'], 'selected' => $selected]];
		}, 'discovery.question_select');
	}

	/** Przestawienie w obrębie sekcji (góra/dół) — alternatywa klawiaturowa dla przeciągania. */
	public static function moveQuestion(int $userId, array $project, array $session, array $question, string $direction, int $expectedSet): void
	{
		self::withSession($userId, $project, $session, $expectedSet, function (array $locked) use ($question, $direction) {
			$siblings = array_values(array_filter(self::questions((int) $locked['id']), fn ($q) => $q['section_id'] === $question['section_id']));
			$index = array_search($question['uuid'], array_column($siblings, 'uuid'), true);

			if ($index === false) {
				throw new ValidationException('question_invalid', 'Pytanie nie istnieje w tej sesji.', null, 404);
			}

			self::swap('discovery_questions', $siblings, (int) $index, $direction);

			return ['bump' => true, 'meta' => ['question' => $question['uuid'], 'direction' => $direction]];
		}, 'discovery.question_move');
	}

	/*--- Duplikacja ---*/

	/**
	 * Nowa sesja z nowymi UUID sesji, sekcji i pytań (pochodzenie w source_*_id). Odpowiedzi kopiowane wyłącznie
	 * po jawnym wyborze — jako nowe odpowiedzi (nowe UUID, źródło „kopia”, autor = osoba kopiująca, wskazanie oryginału).
	 */
	public static function duplicate(int $userId, array $project, array $session, string $title, bool $copyAnswers): array
	{
		global $wpdb;

		self::authorize($userId, $project);
		$title = self::title($title, 'title', 'Podaj nazwę nowej sesji.');
		$projectId = (int) $project['id'];
		$now = current_time('mysql', true);
		$uuid = wp_generate_uuid4();
		$sessions = Tables::name('discovery_sessions');

		$wpdb->query('START TRANSACTION');

		try {
			$wpdb->insert($sessions, [
				'uuid' => $uuid,
				'project_id' => $projectId,
				'title' => $title,
				'goal' => $session['goal'],
				'scope' => $session['scope'],
				'agenda' => $session['agenda'],
				'status' => 'draft',
				'set_version' => 1,
				'lock_version' => 1,
				'source_session_id' => (int) $session['id'],
				'copied_answers' => $copyAnswers ? 1 : 0,
				'created_by' => $userId,
				'updated_by' => $userId,
				'created_at' => $now,
				'updated_at' => $now,
			]);
			$newId = (int) $wpdb->insert_id;
			$sectionMap = [];

			foreach (self::sections((int) $session['id']) as $section) {
				$wpdb->insert(Tables::name('discovery_sections'), [
					'uuid' => wp_generate_uuid4(),
					'project_id' => $projectId,
					'session_id' => $newId,
					'title' => $section['title'],
					'position' => (int) $section['position'],
					'source_section_id' => (int) $section['id'],
					'created_at' => $now,
				]);
				$sectionMap[(int) $section['id']] = (int) $wpdb->insert_id;
			}

			$copied = 0;

			foreach (self::questions((int) $session['id']) as $q) {
				$data = ['category' => $q['category'], 'text' => $q['text'], 'help' => (string) $q['help']];
				$wpdb->insert(Tables::name('discovery_questions'), $data + [
					'uuid' => wp_generate_uuid4(),
					'project_id' => $projectId,
					'session_id' => $newId,
					'section_id' => $q['section_id'] !== null ? ($sectionMap[(int) $q['section_id']] ?? null) : null,
					'position' => (int) $q['position'],
					'origin' => 'copy',
					'selected' => (int) $q['selected'],
					'version' => 1,
					'lock_version' => 1,
					'source_question_id' => (int) $q['id'],
					'status' => 'active',
					'created_by' => $userId,
					'updated_by' => $userId,
					'created_at' => $now,
					'updated_at' => $now,
				]);
				$newQuestionId = (int) $wpdb->insert_id;
				self::insertVersion($projectId, $newQuestionId, 1, $data, $userId, sprintf('Kopia pytania %s (wersja %d) z sesji „%s”', substr($q['uuid'], 0, 8), (int) $q['version'], mb_substr($session['title'], 0, 120)));

				if ($copyAnswers && $q['answer_state'] !== 'empty') {
					$wpdb->insert(Tables::name('discovery_answers'), [
						'uuid' => wp_generate_uuid4(),
						'project_id' => $projectId,
						'session_id' => $newId,
						'question_id' => $newQuestionId,
						'version_no' => 1,
						'question_version' => 1,
						'state' => $q['answer_state'],
						'text' => $q['answer_text'],
						'source' => 'copy',
						'source_note' => mb_substr(sprintf('Kopia odpowiedzi %s (wersja %d, źródło: %s)', substr((string) $q['answer_uuid'], 0, 8), $q['answer_version'], Catalog::label(Catalog::ANSWER_SOURCES, $q['answer_source'])), 0, 255),
						'copied_from_answer_id' => (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . Tables::name('discovery_answers') . ' WHERE uuid = %s', $q['answer_uuid'])),
						'created_by' => $userId,
						'created_at' => $now,
					]);
					$copied++;
				}
			}

			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		ProjectService::touch($projectId, $userId);
		Activity::log($userId, 'discovery.session_duplicate', 'discovery_session', $uuid, $projectId, ['source' => $session['uuid'], 'copy_answers' => $copyAnswers, 'answers' => $copied]);

		return self::find($projectId, $uuid);
	}

	/*--- Wspólne ---*/

	public static function authorize(int $userId, array $project): void
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do edycji Discovery w tym projekcie.', null, 403);
		}

		if ($project['status'] !== 'active') {
			throw new ValidationException('project_archived', 'Projekt jest zarchiwizowany — Discovery jest dostępne tylko do odczytu.', null, 409);
		}
	}

	/**
	 * Operacja na zestawie pod blokadą wiersza sesji. `expectedSet` = set_version widziana przez użytkownika
	 * (null = bez sprawdzania, np. akceptacja propozycji AI, która tylko dopisuje pytanie na końcu).
	 * Callback zwraca ['bump' => bool, 'meta' => [], 'result' => mixed, 'skip_log' => bool].
	 */
	private static function withSession(int $userId, array $project, array $session, ?int $expectedSet, callable $fn, string $action): mixed
	{
		global $wpdb;

		self::authorize($userId, $project);
		$sessions = Tables::name('discovery_sessions');
		$wpdb->query('START TRANSACTION');

		try {
			$locked = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$sessions} WHERE id = %d AND project_id = %d AND deleted_at IS NULL FOR UPDATE", (int) $session['id'], (int) $project['id']), ARRAY_A);

			if (! $locked) {
				throw new ValidationException('session_missing', 'Sesja nie istnieje albo została usunięta.', null, 404);
			}

			if ($expectedSet !== null && (int) $locked['set_version'] !== $expectedSet) {
				throw new ValidationException('set_conflict', sprintf('Zestaw pytań zmienił się w międzyczasie (wersja %d → %d). Nic nie zostało zmienione — sprawdź aktualny stan i powtórz akcję.', $expectedSet, (int) $locked['set_version']), null, 409);
			}

			$out = $fn($locked);

			if ($out['bump'] ?? false) {
				$wpdb->query($wpdb->prepare(
					"UPDATE {$sessions} SET set_version = set_version + 1, status = IF(status IN ('approved', 'completed'), 'draft', status), updated_by = %d, updated_at = %s WHERE id = %d",
					$userId, current_time('mysql', true), (int) $locked['id']
				));
			}

			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		if (! ($out['skip_log'] ?? false)) {
			if ($out['bump'] ?? false) {
				ProjectService::touch((int) $project['id'], $userId);
			}

			Activity::log($userId, $action, 'discovery_session', $session['uuid'], (int) $project['id'], $out['meta'] ?? []);
		}

		return $out['result'] ?? null;
	}

	private static function swap(string $table, array $rows, int $index, string $direction): void
	{
		global $wpdb;

		$target = $direction === 'up' ? $index - 1 : ($direction === 'down' ? $index + 1 : -1);

		if (! in_array($direction, ['up', 'down'], true)) {
			throw new ValidationException('direction_invalid', 'Nieznany kierunek przesunięcia.', null, 422);
		}

		if ($target < 0 || $target >= count($rows)) {
			throw new ValidationException('cannot_move', $direction === 'up' ? 'Element jest już pierwszy.' : 'Element jest już ostatni.', null, 422);
		}

		// Normalizacja pozycji 1..n, potem zamiana — odporne na zdublowane pozycje.
		$ids = array_map(fn ($r) => (int) $r['id'], $rows);
		[$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];

		foreach ($ids as $i => $id) {
			$wpdb->update(Tables::name($table), ['position' => $i + 1], ['id' => $id]);
		}
	}

	private static function nextPosition(string $table, string $where): int
	{
		global $wpdb;

		return (int) $wpdb->get_var('SELECT COALESCE(MAX(position), 0) + 1 FROM ' . Tables::name($table) . ' WHERE ' . $where . ($table === 'discovery_questions' ? " AND status = 'active'" : '')); // $where z liczb całkowitych
	}

	private static function section(int $sessionId, string $uuid): array
	{
		foreach (self::sections($sessionId) as $section) {
			if ($section['uuid'] === $uuid) {
				return $section;
			}
		}

		throw new ValidationException('section_invalid', 'Sekcja nie istnieje w tej sesji.', 'section', 422);
	}

	private static function sectionId(int $sessionId, string $uuid): ?int
	{
		return $uuid === '' ? null : (int) self::section($sessionId, $uuid)['id'];
	}

	private static function sectionExists(int $sessionId, int $id): bool
	{
		return in_array($id, array_map('intval', array_column(self::sections($sessionId), 'id')), true);
	}

	private static function insertVersion(int $projectId, int $questionId, int $version, array $data, int $userId, ?string $note): void
	{
		global $wpdb;

		$wpdb->insert(Tables::name('discovery_question_versions'), [
			'project_id' => $projectId,
			'question_id' => $questionId,
			'version_no' => $version,
			'category' => $data['category'],
			'text' => $data['text'],
			'help' => $data['help'],
			'change_note' => $note !== null ? mb_substr($note, 0, 255) : null,
			'created_by' => $userId,
			'created_at' => current_time('mysql', true),
		]);
	}

	/** @return array{title: string, goal: string, scope: string, agenda: string} */
	private static function sessionData(array $input): array
	{
		$data = ['title' => self::title((string) ($input['title'] ?? ''), 'title', 'Podaj nazwę sesji.')];

		foreach (['goal', 'scope', 'agenda'] as $field) {
			$data[$field] = trim(sanitize_textarea_field((string) ($input[$field] ?? '')));

			if (mb_strlen($data[$field]) > Catalog::LONG_MAX) {
				throw new ValidationException('too_long', sprintf('Pole może mieć do %d znaków.', Catalog::LONG_MAX), $field);
			}
		}

		return $data;
	}

	/** @return array{text: string, help: string, category: string} */
	private static function questionData(array $input): array
	{
		$text = trim(sanitize_textarea_field((string) ($input['text'] ?? '')));
		$help = trim(sanitize_textarea_field((string) ($input['help'] ?? '')));
		$category = (string) ($input['category'] ?? '');

		if ($text === '') {
			throw new ValidationException('text_required', 'Wpisz treść pytania.', 'text');
		}

		if (mb_strlen($text) > Catalog::TEXT_MAX || mb_strlen($help) > Catalog::HELP_MAX) {
			throw new ValidationException('too_long', sprintf('Pytanie i notatka dla prowadzącego mogą mieć do %d znaków.', Catalog::TEXT_MAX), 'text');
		}

		if (! isset(KnowledgeCatalog::CATEGORIES[$category])) {
			throw new ValidationException('category_invalid', 'Wybierz obszar wiedzy, którego dotyczy pytanie.', 'category');
		}

		return ['text' => $text, 'help' => $help, 'category' => $category];
	}

	private static function title(string $value, string $field, string $message): string
	{
		$value = trim(sanitize_text_field($value));

		if ($value === '') {
			throw new ValidationException('title_required', $message, $field);
		}

		if (mb_strlen($value) > Catalog::TITLE_MAX) {
			throw new ValidationException('too_long', sprintf('Nazwa może mieć do %d znaków.', Catalog::TITLE_MAX), $field);
		}

		return $value;
	}

	private static function decorate(array $row): array
	{
		$row['set_approved'] = in_array($row['status'], ['approved', 'completed'], true) && (int) $row['approved_set_version'] === (int) $row['set_version'];
		$row['changed_after_approval'] = $row['approved_set_version'] !== null && ! $row['set_approved'];

		return $row;
	}
}
