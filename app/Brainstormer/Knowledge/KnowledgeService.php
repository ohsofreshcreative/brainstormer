<?php

namespace App\Brainstormer\Knowledge;

use App\Brainstormer\Auth\ProjectPolicy;
use App\Brainstormer\Projects\ProjectService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Zapis wiedzy. Każda zmiana treści tworzy nową, niemutowalną rewizję (status „do przeglądu”);
 * zatwierdzona rewizja pozostaje obowiązująca, dopóki nowa nie zostanie zatwierdzona.
 * Optimistic locking na `knowledge_items.lock_version` + blokada wiersza w transakcji.
 * Zapis na nieaktualnej wersji nie nadpisuje zmian: trafia do `knowledge_pending_edits` (409).
 */
class KnowledgeService
{
	public const TITLE_MAX = 190;
	public const BODY_MAX = 20_000;
	public const NOTE_MAX = 500;

	/** @param string $origin manual | ai | ai_fixture (propozycja AI zaakceptowana przez człowieka — nadal rewizja do przeglądu) | discovery (synteza Discovery, etap 08) */
	public static function create(int $userId, array $project, array $input, string $origin = 'manual'): array
	{
		global $wpdb;

		self::authorize($userId, $project);
		$data = self::sanitize($input);
		$refs = SourceRefs::resolve((int) $project['id'], $data['refs']);
		self::requireEvidence($data, $refs);

		$now = current_time('mysql', true);
		$uuid = wp_generate_uuid4();

		$wpdb->query('START TRANSACTION');

		try {
			$wpdb->insert(Tables::name('knowledge_items'), [
				'uuid' => $uuid,
				'project_id' => (int) $project['id'],
				'category' => $data['category'],
				'origin' => in_array($origin, ['manual', 'ai', 'ai_fixture', 'discovery'], true) ? $origin : 'manual',
				'revision_count' => 0,
				'lock_version' => 1,
				'created_by' => $userId,
				'updated_by' => $userId,
				'created_at' => $now,
				'updated_at' => $now,
			]);
			$itemId = (int) $wpdb->insert_id;

			if (! $itemId) {
				throw new \RuntimeException('knowledge_item_insert');
			}

			$revisionId = self::insertRevision((int) $project['id'], $itemId, 1, $data, $refs, $userId, null);
			$wpdb->update(Tables::name('knowledge_items'), ['current_revision_id' => $revisionId, 'revision_count' => 1], ['id' => $itemId]);
			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		ProjectService::touch((int) $project['id'], $userId);
		Activity::log($userId, 'knowledge.create', 'knowledge_item', $uuid, (int) $project['id'], ['revision' => 1, 'type' => $data['type']]);

		return KnowledgeRepository::find((int) $project['id'], $uuid);
	}

	/**
	 * Nowa rewizja. `$lockVersion` = wersja, którą użytkownik edytował.
	 * @param array|null $fromPending zapis odłożony, który jest właśnie stosowany (bez tworzenia kolejnego przy konflikcie)
	 */
	public static function update(int $userId, array $project, array $item, array $input, int $lockVersion, ?array $fromPending = null): array
	{
		global $wpdb;

		self::authorize($userId, $project);
		$data = self::sanitize($input);
		$refs = SourceRefs::resolve((int) $project['id'], $data['refs']);
		self::requireEvidence($data, $refs);

		$items = Tables::name('knowledge_items');
		$wpdb->query('START TRANSACTION');

		try {
			$locked = $wpdb->get_row($wpdb->prepare(
				"SELECT id, lock_version, current_revision_id, revision_count FROM {$items} WHERE id = %d AND project_id = %d FOR UPDATE",
				(int) $item['id'],
				(int) $project['id']
			), ARRAY_A);

			if (! $locked) {
				throw new ValidationException('not_found', 'Wpis nie istnieje w tym projekcie.', null, 404);
			}

			if ((int) $locked['lock_version'] !== $lockVersion) {
				$wpdb->query('ROLLBACK');
				$pendingUuid = $fromPending['uuid'] ?? self::storePending($userId, $project, $item, $data, $lockVersion, (int) ($input['base_revision'] ?? 0));
				Activity::log($userId, 'knowledge.edit_conflict', 'knowledge_item', $item['uuid'], (int) $project['id'], ['pending' => $pendingUuid]);

				throw new EditConflictException($pendingUuid);
			}

			$current = KnowledgeRepository::revisionById((int) $project['id'], (int) $locked['current_revision_id']);

			if (self::sameAs($current, $data, $refs, (int) $project['id'])) {
				throw new ValidationException('no_changes', 'Brak zmian względem bieżącej rewizji — nic nie zapisano.', 'title');
			}

			$revisionNo = (int) $locked['revision_count'] + 1;
			$revisionId = self::insertRevision((int) $project['id'], (int) $item['id'], $revisionNo, $data, $refs, $userId, (int) $current['id']);

			$wpdb->query($wpdb->prepare(
				"UPDATE {$items} SET current_revision_id = %d, revision_count = %d, category = %s, lock_version = lock_version + 1, updated_by = %d, updated_at = %s WHERE id = %d",
				$revisionId, $revisionNo, $data['category'], $userId, current_time('mysql', true), (int) $item['id']
			));
			$wpdb->query('COMMIT');
		} catch (EditConflictException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		ProjectService::touch((int) $project['id'], $userId);
		Activity::log($userId, 'knowledge.revise', 'knowledge_item', $item['uuid'], (int) $project['id'], ['revision' => $revisionNo]);

		return KnowledgeRepository::revisionById((int) $project['id'], $revisionId);
	}

	/** Przegląd bieżącej rewizji: approve | reject. Zmiana zatwierdzonej rewizji emituje zdarzenie i znaczniki stale. */
	public static function review(int $userId, array $project, array $item, string $decision, int $lockVersion, string $note = ''): void
	{
		self::authorize($userId, $project);

		if (! in_array($decision, ['approve', 'reject'], true)) {
			throw new ValidationException('decision_invalid', 'Nieznana decyzja przeglądu.');
		}

		self::applyReview($userId, $project, (int) $item['id'], $decision, $lockVersion, mb_substr(sanitize_textarea_field($note), 0, self::NOTE_MAX));
	}

	/** Odrzucenie bieżącej rewizji bez kontroli wersji formularza (rozstrzygnięcie konfliktu źródeł). */
	public static function rejectCurrent(int $userId, array $project, int $itemId, string $note): void
	{
		self::applyReview($userId, $project, $itemId, 'reject', null, $note);
	}

	public static function applyPending(int $userId, array $project, array $item, array $pending, int $lockVersion): array
	{
		global $wpdb;

		if ($pending['resolved_at'] !== null) {
			throw new ValidationException('pending_resolved', 'Ten odłożony zapis został już rozstrzygnięty.', null, 409);
		}

		$payload = json_decode((string) $pending['payload'], true) ?: [];
		$revision = self::update($userId, $project, $item, $payload, $lockVersion, $pending);

		$wpdb->update(Tables::name('knowledge_pending_edits'), [
			'resolved_at' => current_time('mysql', true),
			'resolved_by' => $userId,
			'resolution' => 'applied',
			'resolved_revision_id' => (int) $revision['id'],
		], ['id' => (int) $pending['id'], 'project_id' => (int) $project['id']]);

		Activity::log($userId, 'knowledge.pending_applied', 'knowledge_item', $item['uuid'], (int) $project['id'], ['pending' => $pending['uuid'], 'revision' => (int) $revision['revision_no']]);

		return $revision;
	}

	/** Odrzucenie odłożonego zapisu: treść zostaje w bazie (audyt), znika tylko z listy do decyzji. */
	public static function discardPending(int $userId, array $project, array $item, array $pending): void
	{
		global $wpdb;

		self::authorize($userId, $project);

		$wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('knowledge_pending_edits') . " SET resolved_at = %s, resolved_by = %d, resolution = 'discarded'
			WHERE id = %d AND project_id = %d AND resolved_at IS NULL",
			current_time('mysql', true), $userId, (int) $pending['id'], (int) $project['id']
		));

		Activity::log($userId, 'knowledge.pending_discarded', 'knowledge_item', $item['uuid'], (int) $project['id'], ['pending' => $pending['uuid']]);
	}

	public static function authorize(int $userId, array $project): void
	{
		if (! ProjectPolicy::canEdit($userId, (int) $project['id'])) {
			throw new ValidationException('forbidden', 'Nie masz uprawnień do zmiany wiedzy tego projektu.', null, 403);
		}

		if (($project['status'] ?? 'active') !== 'active') {
			throw new ValidationException('project_archived', 'Projekt jest zarchiwizowany — wiedza jest tylko do odczytu.', null, 409);
		}
	}

	/** @return array{type: string, category: string, title: string, body: string, confidence: ?string, evidence_note: string, change_note: string, refs: string[]} */
	public static function sanitize(array $input): array
	{
		$data = [
			'type' => (string) ($input['type'] ?? ''),
			'category' => (string) ($input['category'] ?? ''),
			'title' => trim(sanitize_text_field((string) ($input['title'] ?? ''))),
			'body' => trim(sanitize_textarea_field((string) ($input['body'] ?? ''))),
			'confidence' => (string) ($input['confidence'] ?? ''),
			'evidence_note' => trim(sanitize_textarea_field((string) ($input['evidence_note'] ?? ''))),
			'change_note' => trim(sanitize_text_field((string) ($input['change_note'] ?? ''))),
			'refs' => array_values(array_filter(array_map('strval', (array) ($input['refs'] ?? [])), 'strlen')),
		];

		if (! isset(Catalog::TYPES[$data['type']])) {
			throw new ValidationException('type_invalid', 'Wybierz typ wpisu.', 'type');
		}

		if (! isset(Catalog::CATEGORIES[$data['category']])) {
			throw new ValidationException('category_invalid', 'Wybierz kategorię.', 'category');
		}

		if ($data['title'] === '') {
			throw new ValidationException('title_required', 'Podaj krótki tytuł wpisu.', 'title');
		}

		if ($data['body'] === '') {
			throw new ValidationException('body_required', 'Opisz treść wpisu.', 'body');
		}

		if (mb_strlen($data['title']) > self::TITLE_MAX) {
			throw new ValidationException('too_long', sprintf('Tytuł może mieć najwyżej %d znaków.', self::TITLE_MAX), 'title');
		}

		if (mb_strlen($data['body']) > self::BODY_MAX) {
			throw new ValidationException('too_long', sprintf('Treść może mieć najwyżej %d znaków.', self::BODY_MAX), 'body');
		}

		if (! isset(Catalog::CONFIDENCE[$data['confidence']])) {
			throw new ValidationException('confidence_invalid', 'Nieznana ocena pewności.', 'confidence');
		}

		$data['confidence'] = $data['confidence'] === '' ? null : $data['confidence'];
		$data['evidence_note'] = mb_substr($data['evidence_note'], 0, self::NOTE_MAX);
		$data['change_note'] = mb_substr($data['change_note'], 0, self::NOTE_MAX);

		return $data;
	}

	/** Fakt bez źródła nie jest faktem — pozostałe typy mają jawnie oznaczony brak evidence. */
	private static function requireEvidence(array $data, array $refs): void
	{
		if ($data['type'] === 'fact' && array_filter($refs, [SourceRefs::class, 'isEvidence']) === []) {
			throw new ValidationException('fact_requires_source', 'Fakt wymaga źródła. Wskaż fragment materiału lub notatkę albo zapisz wpis jako hipotezę.', 'refs');
		}
	}

	private static function insertRevision(int $projectId, int $itemId, int $revisionNo, array $data, array $refs, int $userId, ?int $baseRevisionId): int
	{
		global $wpdb;

		$now = current_time('mysql', true);
		$uuid = wp_generate_uuid4();

		$ok = $wpdb->insert(Tables::name('knowledge_revisions'), [
			'uuid' => $uuid,
			'project_id' => $projectId,
			'item_id' => $itemId,
			'revision_no' => $revisionNo,
			'base_revision_id' => $baseRevisionId,
			'type' => $data['type'],
			'category' => $data['category'],
			'title' => $data['title'],
			'body' => $data['body'],
			'confidence' => $data['confidence'],
			'evidence' => array_filter($refs, [SourceRefs::class, 'isEvidence']) ? 'sourced' : 'none',
			'evidence_note' => $data['evidence_note'] !== '' ? $data['evidence_note'] : null,
			'change_note' => $data['change_note'] !== '' ? $data['change_note'] : null,
			'status' => 'review',
			'created_by' => $userId,
			'created_at' => $now,
		]);

		if (! $ok) {
			throw new \RuntimeException('knowledge_revision_insert');
		}

		$revisionId = (int) $wpdb->insert_id;

		foreach ($refs as $ref) {
			$wpdb->insert(Tables::name('knowledge_source_refs'), $ref + ['project_id' => $projectId, 'revision_id' => $revisionId, 'created_at' => $now]);

			if ($ref['ref_kind'] === 'chunk') {
				// Rejestr użycia materiału (etap 03): materiał używany przez wiedzę nie może zostać usunięty.
				$wpdb->insert(Tables::name('source_references'), [
					'project_id' => $projectId,
					'source_id' => $ref['source_id'],
					'source_version_id' => $ref['source_version_id'],
					'ref_type' => 'knowledge_revision',
					'ref_id' => $uuid,
					'created_at' => $now,
				]);
			}
		}

		return $revisionId;
	}

	private static function applyReview(int $userId, array $project, int $itemId, string $decision, ?int $lockVersion, string $note): void
	{
		global $wpdb;

		$items = Tables::name('knowledge_items');
		$projectId = (int) $project['id'];
		$now = current_time('mysql', true);
		$wpdb->query('START TRANSACTION');

		try {
			$locked = $wpdb->get_row($wpdb->prepare(
				"SELECT id, uuid, lock_version, current_revision_id, approved_revision_id FROM {$items} WHERE id = %d AND project_id = %d FOR UPDATE",
				$itemId,
				$projectId
			), ARRAY_A);

			if (! $locked) {
				throw new ValidationException('not_found', 'Wpis nie istnieje w tym projekcie.', null, 404);
			}

			if ($lockVersion !== null && (int) $locked['lock_version'] !== $lockVersion) {
				throw new ValidationException('conflict', 'Wpis zmienił się od otwarcia strony — sprawdź bieżącą rewizję i ponów decyzję.', null, 409);
			}

			$current = KnowledgeRepository::revisionById($projectId, (int) $locked['current_revision_id']);
			$from = $locked['approved_revision_id'] !== null ? (int) $locked['approved_revision_id'] : null;
			$to = $from;

			if ($decision === 'approve') {
				if ($current['status'] === 'approved') {
					throw new ValidationException('already_approved', 'Ta rewizja jest już zatwierdzona.');
				}

				if (ConflictService::openCountForItem($projectId, $itemId) > 0) {
					throw new ValidationException('conflict_open', 'Wpis ma nierozstrzygnięty konflikt źródeł — rozstrzygnij go przed zatwierdzeniem.', null, 409);
				}

				if ($current['type'] === 'fact' && $current['evidence'] !== 'sourced') {
					throw new ValidationException('fact_requires_source', 'Fakt bez źródła nie może zostać zatwierdzony.', 'refs');
				}

				$to = (int) $current['id'];
				$status = 'approved';
			} else {
				if ($current['status'] === 'rejected') {
					throw new ValidationException('already_rejected', 'Ta rewizja jest już odrzucona.');
				}

				if ($from === (int) $current['id']) {
					$to = null;
				}

				$status = 'rejected';
			}

			$wpdb->update(Tables::name('knowledge_revisions'), [
				'status' => $status,
				'reviewed_by' => $userId,
				'reviewed_at' => $now,
				'review_note' => $note !== '' ? $note : null,
			], ['id' => (int) $current['id'], 'project_id' => $projectId]);

			$wpdb->query($wpdb->prepare(
				"UPDATE {$items} SET approved_revision_id = " . ($to === null ? 'NULL' : (int) $to) . ', lock_version = lock_version + 1, updated_by = %d, updated_at = %s WHERE id = %d',
				$userId, $now, $itemId
			));

			$event = null;

			if ($from !== $to) {
				$event = DependencyService::recordChange($projectId, $itemId, $from, $to, $to === null ? 'withdrawn' : 'approved', $userId);
			}

			$wpdb->query('COMMIT');
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK');
			throw $e;
		}

		Activity::log($userId, 'knowledge.' . ($decision === 'approve' ? 'approve' : 'reject'), 'knowledge_item', $locked['uuid'], $projectId, array_filter([
			'revision' => (int) $current['revision_no'],
			'change_event' => $event['uuid'] ?? null,
			'stale_marks' => $event['marks'] ?? null,
		]));
	}

	private static function storePending(int $userId, array $project, array $item, array $data, int $lockVersion, int $baseRevisionNo): string
	{
		global $wpdb;

		$uuid = wp_generate_uuid4();
		$base = $baseRevisionNo > 0 ? KnowledgeRepository::revision((int) $project['id'], (int) $item['id'], $baseRevisionNo) : null;

		$wpdb->insert(Tables::name('knowledge_pending_edits'), [
			'uuid' => $uuid,
			'project_id' => (int) $project['id'],
			'item_id' => (int) $item['id'],
			'base_lock_version' => $lockVersion,
			'base_revision_id' => $base['id'] ?? null,
			'payload' => wp_json_encode($data),
			'created_by' => $userId,
			'created_at' => current_time('mysql', true),
		]);

		return $uuid;
	}

	private static function sameAs(array $current, array $data, array $refs, int $projectId): bool
	{
		foreach (['type', 'category', 'title', 'body'] as $field) {
			if ($current[$field] !== $data[$field]) {
				return false;
			}
		}

		if (($current['confidence'] ?? null) !== $data['confidence'] || (string) $current['evidence_note'] !== $data['evidence_note']) {
			return false;
		}

		$existing = array_column(SourceRefs::forRevision($projectId, (int) $current['id']), 'token');
		$new = $data['refs'];
		sort($existing);
		sort($new);

		return $existing === array_values(array_unique($new));
	}
}
