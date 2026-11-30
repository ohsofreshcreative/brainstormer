<?php

namespace App\Brainstormer\Ai;

use App\Brainstormer\Knowledge\EditConflictException;
use App\Brainstormer\Knowledge\KnowledgeRepository;
use App\Brainstormer\Knowledge\KnowledgeService;
use App\Brainstormer\Knowledge\SourceRefs;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\TextDiff;
use App\Brainstormer\Support\ValidationException;

/**
 * Przegląd propozycji AI. AI nigdy nie zapisuje do wiedzy/raportu samo: dopiero akceptacja człowieka stosuje zmianę
 * przez serwis domenowy (rewizja ze statusem „do przeglądu”, z ponowną walidacją źródeł w projekcie).
 * Kontrola wersji: propozycja zmiany wpisu pamięta `base_revision_id`; jeśli wpis zmienił się od generowania →
 * konflikt (409), nic nie jest nadpisywane. Statusy: pending → accepted | rejected | conflict.
 */
class ProposalService
{
	public static function accept(int $userId, array $project, array $proposal, array $edits = []): array
	{
		GenerationService::authorize($userId, $project);
		$projectId = (int) $project['id'];

		if ($proposal['status'] !== 'pending') {
			throw new ValidationException('proposal_decided', 'Ta propozycja została już rozstrzygnięta.', null, 409);
		}

		if ($proposal['target_type'] === 'discovery_question') {
			return self::acceptQuestion($userId, $project, $proposal, $edits);
		}

		$applies = Prompts::KINDS[$proposal['kind']]['applies_in'] ?? null;

		if (! in_array($proposal['target_type'], ['knowledge_new', 'knowledge_item'], true)) {
			throw new ValidationException('apply_unavailable', 'Zastosowanie tej propozycji będzie możliwe w module docelowym (' . ($applies ?? 'kolejny etap') . '). Możesz ją odrzucić albo zostawić do przeglądu.', null, 409);
		}

		$payload = $proposal['payload_data'];
		$input = [
			'type' => $payload['type'],
			'category' => $payload['category'],
			'title' => array_key_exists('title', $edits) ? (string) $edits['title'] : $payload['title'],
			'body' => array_key_exists('body', $edits) ? (string) $edits['body'] : $payload['body'],
			'confidence' => $payload['confidence'] ?? '',
			'refs' => $proposal['refs_data']['tokens'] ?? [],
			'change_note' => sprintf('Propozycja AI %s (%s, %s@%d)', substr($proposal['uuid'], 0, 8), strtoupper($proposal['mode']), $proposal['prompt_id'], $proposal['prompt_version']),
			'evidence_note' => '',
		];
		$item = null;

		if ($proposal['target_type'] === 'knowledge_item') {
			$item = KnowledgeRepository::find($projectId, (string) $proposal['target_id']);

			if (! $item || (int) $item['current_revision_id'] !== (int) $proposal['base_revision_id']) {
				self::markConflict($proposal);
				Activity::log($userId, 'ai.proposal_conflict', 'generation_proposal', $proposal['uuid'], $projectId);

				throw new ValidationException('proposal_stale', 'Wpis zmienił się od wygenerowania propozycji (inna rewizja bazowa). Nic nie zostało nadpisane — porównaj zmiany i zleć nową propozycję.', null, 409);
			}
		}

		if (! self::transition($proposal, ['pending'], 'accepted', $userId, '')) {
			throw new ValidationException('proposal_decided', 'Ta propozycja została już rozstrzygnięta.', null, 409);
		}

		try {
			$applied = $item === null
				? KnowledgeService::create($userId, $project, $input, $proposal['mode'] === 'live' ? 'ai' : 'ai_fixture')['uuid']
				: KnowledgeService::update($userId, $project, $item, $input + ['base_revision' => $item['revision_no']], (int) $item['lock_version'])['uuid'];
		} catch (EditConflictException $e) {
			self::markConflict($proposal, 'accepted');

			throw new ValidationException('proposal_stale', 'Wpis zmienił się w trakcie akceptacji. Treść propozycji zachowano jako odłożony zapis wpisu — nic nie zginęło.', null, 409);
		} catch (\Throwable $e) {
			self::revert($proposal);
			throw $e;
		}

		self::update((int) $proposal['id'], ['applied_ref' => $item ? $item['uuid'] : $applied]);
		Activity::log($userId, 'ai.proposal_accept', 'generation_proposal', $proposal['uuid'], $projectId, ['target' => $proposal['target_type'], 'edited' => $edits !== []]);

		return self::find($projectId, $proposal['uuid']);
	}

	/**
	 * Pytanie Discovery: dopisane na końcu sesji (bez sekcji) jako wersja 1 z pochodzeniem ai/ai_fixture.
	 * Sesja z propozycji (target_id) musi nadal istnieć — inaczej konflikt; propozycja bez sesji wymaga wyboru.
	 */
	private static function acceptQuestion(int $userId, array $project, array $proposal, array $edits): array
	{
		$projectId = (int) $project['id'];
		$payload = $proposal['payload_data'];
		$sessionUuid = $proposal['target_id'] ?: (string) ($edits['session'] ?? '');

		if ($sessionUuid === '') {
			throw new ValidationException('session_required', 'Wybierz sesję Discovery, do której trafi pytanie.', 'session', 422);
		}

		$session = \App\Brainstormer\Discovery\DiscoveryService::find($projectId, $sessionUuid);

		if (! $session) {
			if ($proposal['target_id']) {
				self::markConflict($proposal);
				Activity::log($userId, 'ai.proposal_conflict', 'generation_proposal', $proposal['uuid'], $projectId);

				throw new ValidationException('proposal_stale', 'Sesja Discovery, dla której wygenerowano pytanie, została usunięta. Nic nie zostało dodane.', null, 409);
			}

			throw new ValidationException('session_invalid', 'Wybrana sesja Discovery nie istnieje w tym projekcie.', 'session', 422);
		}

		$input = [
			'text' => array_key_exists('text', $edits) ? (string) $edits['text'] : $payload['text'],
			'category' => array_key_exists('category', $edits) ? (string) $edits['category'] : $payload['category'],
			'help' => isset($payload['help']) ? (string) $payload['help'] : (($payload['rationale'] ?? '') !== '' ? 'Uzasadnienie AI: ' . $payload['rationale'] : ''),
			'section' => (string) ($edits['section'] ?? $payload['section'] ?? ''),
		];

		if (! self::transition($proposal, ['pending'], 'accepted', $userId, '')) {
			throw new ValidationException('proposal_decided', 'Ta propozycja została już rozstrzygnięta.', null, 409);
		}

		try {
			$questionUuid = \App\Brainstormer\Discovery\DiscoveryService::addQuestion($userId, $project, $session, $input, $proposal['mode'] === 'live' ? 'ai' : 'ai_fixture', (int) $proposal['id']);
		} catch (\Throwable $e) {
			self::revert($proposal);
			throw $e;
		}

		self::update((int) $proposal['id'], ['applied_ref' => $questionUuid]);
		Activity::log($userId, 'ai.proposal_accept', 'generation_proposal', $proposal['uuid'], $projectId, ['target' => 'discovery_question', 'session' => $session['uuid'], 'edited' => $edits !== []]);

		return self::find($projectId, $proposal['uuid']);
	}

	public static function reject(int $userId, array $project, array $proposal, string $note): void
	{
		GenerationService::authorize($userId, $project);

		if (! self::transition($proposal, ['pending', 'conflict'], 'rejected', $userId, mb_substr(sanitize_text_field($note), 0, 500))) {
			throw new ValidationException('proposal_decided', 'Ta propozycja została już rozstrzygnięta.', null, 409);
		}

		Activity::log($userId, 'ai.proposal_reject', 'generation_proposal', $proposal['uuid'], (int) $project['id']);
	}

	/** Dane do widoku: źródła z cytatami (ponownie rozwiązane w projekcie) i diff względem bieżącej rewizji. */
	public static function review(array $project, array $proposal): array
	{
		$projectId = (int) $project['id'];
		$sources = [];

		foreach ($proposal['refs_data']['tokens'] ?? [] as $token) {
			if (str_starts_with($token, 'knowledge:')) {
				$item = KnowledgeRepository::find($projectId, substr($token, 10));
				$sources[] = ['label' => $item ? 'Wiedza: ' . $item['title'] : 'Wiedza (wpis niedostępny)', 'excerpt' => '', 'ok' => (bool) $item];
				continue;
			}

			try {
				$row = SourceRefs::resolve($projectId, [$token])[0];
				$sources[] = ['label' => $row['ref_kind'] === 'note' ? 'Notatka' : \App\Brainstormer\Sources\SourceRepository::locatorLabel($row['locator']), 'excerpt' => $row['excerpt'], 'ok' => true];
			} catch (ValidationException) {
				$sources[] = ['label' => 'Źródło niedostępne (usunięte lub poza projektem)', 'excerpt' => '', 'ok' => false];
			}
		}

		$diff = null;
		$current = null;

		if ($proposal['target_type'] === 'knowledge_item' && ($item = KnowledgeRepository::find($projectId, (string) $proposal['target_id']))) {
			$current = $item;
			$base = KnowledgeRepository::revisionById($projectId, (int) $proposal['base_revision_id']);
			$diff = [
				'title' => TextDiff::lines((string) ($base['title'] ?? ''), $proposal['payload_data']['title']),
				'body' => TextDiff::lines((string) ($base['body'] ?? ''), $proposal['payload_data']['body']),
				'base' => $base,
				'stale' => (int) $item['current_revision_id'] !== (int) $proposal['base_revision_id'],
			];
		}

		return ['sources' => $sources, 'diff' => $diff, 'current' => $current];
	}

	public static function find(int $projectId, string $uuid): ?array
	{
		return self::query($projectId, 'p.uuid = %s', [$uuid])[0] ?? null;
	}

	public static function forRun(int $projectId, int $runId): array
	{
		return self::query($projectId, 'p.run_id = %d', [$runId], 100);
	}

	public static function forProject(int $projectId, string $status = 'pending', int $limit = 50): array
	{
		return self::query($projectId, 'p.status = %s', [$status], $limit);
	}

	public static function counts(int $projectId): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS n FROM ' . Tables::name('generation_proposals') . ' WHERE project_id = %d GROUP BY status', $projectId), ARRAY_A) ?: [];

		return array_map('intval', array_column($rows, 'n', 'status'));
	}

	private static function transition(array $proposal, array $from, string $to, int $userId, string $note): bool
	{
		global $wpdb;

		$in = implode(',', array_map(fn ($s) => $wpdb->prepare('%s', $s), $from));

		return $wpdb->query($wpdb->prepare(
			'UPDATE ' . Tables::name('generation_proposals') . " SET status = %s, decided_by = %d, decided_at = %s, decision_note = %s WHERE id = %d AND status IN ({$in})",
			$to, $userId, current_time('mysql', true), $note !== '' ? $note : null, (int) $proposal['id']
		)) === 1;
	}

	private static function markConflict(array $proposal, string $from = 'pending'): void
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare('UPDATE ' . Tables::name('generation_proposals') . " SET status = 'conflict', decided_at = NULL, decided_by = NULL WHERE id = %d AND status = %s", (int) $proposal['id'], $from));
	}

	private static function revert(array $proposal): void
	{
		global $wpdb;

		$wpdb->query($wpdb->prepare('UPDATE ' . Tables::name('generation_proposals') . " SET status = 'pending', decided_at = NULL, decided_by = NULL WHERE id = %d AND status = 'accepted'", (int) $proposal['id']));
	}

	private static function update(int $id, array $fields): void
	{
		global $wpdb;

		$wpdb->update(Tables::name('generation_proposals'), $fields, ['id' => $id]);
	}

	private static function query(int $projectId, string $where, array $args, int $limit = 1): array
	{
		global $wpdb;

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT p.*, r.uuid AS run_uuid, r.prompt_id, r.prompt_version, r.schema_version, r.input_hash, r.model, r.provider, r.snapshot_id, r.created_at AS run_created_at
			FROM ' . Tables::name('generation_proposals') . ' p
			JOIN ' . Tables::name('generation_runs') . " r ON r.id = p.run_id AND r.project_id = p.project_id
			WHERE p.project_id = %d AND {$where} ORDER BY p.run_id DESC, p.position LIMIT %d",
			$projectId, ...array_merge($args, [$limit])
		), ARRAY_A) ?: [];

		foreach ($rows as &$row) {
			$row['payload_data'] = json_decode((string) $row['payload'], true) ?: [];
			$row['refs_data'] = json_decode((string) $row['refs'], true) ?: ['ids' => [], 'tokens' => []];
			$row['flag_list'] = array_values(array_filter(explode(',', (string) $row['flags'])));
		}

		return $rows;
	}
}
