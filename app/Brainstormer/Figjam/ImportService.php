<?php

namespace App\Brainstormer\Figjam;

use App\Brainstormer\Discovery\AnswerConflictException;
use App\Brainstormer\Discovery\AnswerService;
use App\Brainstormer\Discovery\DiscoveryService;
use App\Brainstormer\Support\Activity;
use App\Brainstormer\Support\Tables;
use App\Brainstormer\Support\ValidationException;

/**
 * Import figjam_to_app: walidacja (schemat, wersja, zakres projekt/sesja, pytania sesji, duplikaty) → plan zmian
 * (podgląd) → zastosowanie po decyzjach operatora. Plan jest liczony z treści, więc ponowny import tych samych
 * danych (ten sam lub nowy batch_id, także po przerwanym zastosowaniu) nic nie mnoży. Brak node lub pusta karteczka
 * to ostrzeżenie — nic nie jest usuwane. Konflikt (zmiana po obu stronach) wymaga wyboru wersji.
 */
class ImportService
{
	public const DECISIONS = ['board', 'app'];
	private const APPLY_TAKEOVER = 600;

	public static function preview(int $userId, array $project, array $session, string $raw): array
	{
		global $wpdb;

		DiscoveryService::authorize($userId, $project);

		try {
			$doc = Exchange::parseImport($raw);
			self::checkScope($project, $session, $doc);
		} catch (ImportRejected $e) {
			Activity::log($userId, 'figjam.import_rejected', 'discovery_session', $session['uuid'], (int) $project['id'], ['reason' => $e->reason]);

			throw $e;
		}

		$payload = wp_json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$sha = hash('sha256', $payload);
		$table = Tables::name('figjam_batches');
		$existing = BoardExport::find((int) $project['id'], (int) $session['id'], $doc['batch_id'], 'import');

		if ($existing && ! hash_equals($existing['sha256'], $sha)) {
			Activity::log($userId, 'figjam.import_rejected', 'figjam_batch', $doc['batch_id'], (int) $project['id'], ['reason' => 'batch_mismatch']);

			throw new ImportRejected('batch_mismatch', ['Plugin generuje nowy batch_id przy każdym zebraniu odpowiedzi — zbierz odpowiedzi ponownie zamiast edytować plik.'], 409);
		}

		if ($existing && $existing['status'] === 'applied') {
			return $existing;
		}

		$plan = self::plan($project, $session, $doc);
		$binding = NodeMap::binding((int) $session['id'], $doc['board']['file_key']);
		$fields = [
			'binding_id' => $binding['id'] ?? null,
			'status' => $existing['status'] ?? 'previewed',
			'set_version' => (int) $doc['set_version'],
			'plan' => wp_json_encode($plan, JSON_UNESCAPED_UNICODE),
			'plan_hash' => self::hashPlan($plan),
			'summary' => wp_json_encode(['counts' => $plan['counts'], 'file_key' => $doc['board']['file_key']]),
		];

		if ($existing) {
			$wpdb->update($table, $fields, ['id' => (int) $existing['id']]);
		} else {
			$wpdb->insert($table, $fields + [
				'uuid' => $doc['batch_id'],
				'project_id' => (int) $project['id'],
				'session_id' => (int) $session['id'],
				'direction' => 'import',
				'sha256' => $sha,
				'payload' => $payload,
				'created_by' => $userId,
				'created_at' => current_time('mysql', true),
			]);
		}

		Activity::log($userId, 'figjam.import_preview', 'figjam_batch', $doc['batch_id'], (int) $project['id'], ['session' => $session['uuid'], 'counts' => $plan['counts']]);

		return BoardExport::find((int) $project['id'], (int) $session['id'], $doc['batch_id'], 'import');
	}

	/**
	 * @param array<string, string> $decisions klucze „q:<uuid>” / „a:<uuid>” → board|app
	 * @return array{noop: bool, batch: array}
	 */
	public static function apply(int $userId, array $project, array $session, array $batch, array $decisions, string $planHash): array
	{
		global $wpdb;

		DiscoveryService::authorize($userId, $project);
		$table = Tables::name('figjam_batches');

		if ($batch['status'] === 'applied') {
			return ['noop' => true, 'batch' => $batch];
		}

		$doc = json_decode($batch['payload'], true);
		$plan = self::plan($project, $session, $doc);

		if (! hash_equals(self::hashPlan($plan), $planHash)) {
			$wpdb->update($table, ['plan' => wp_json_encode($plan, JSON_UNESCAPED_UNICODE), 'plan_hash' => self::hashPlan($plan), 'summary' => wp_json_encode(['counts' => $plan['counts'], 'file_key' => $doc['board']['file_key']])], ['id' => (int) $batch['id']]);

			throw new ValidationException('preview_stale', 'Stan sesji zmienił się od podglądu. Podgląd został przeliczony — sprawdź go i zatwierdź ponownie.', null, 409);
		}

		$missing = [];

		foreach ($plan['items'] as $item) {
			foreach (self::decisionKeys($item) as $key) {
				if (! in_array($decisions[$key] ?? '', self::DECISIONS, true)) {
					$missing[] = $key;
				}
			}
		}

		if ($missing) {
			throw new ValidationException('decision_required', sprintf('Wybierz wersję dla %d konfliktów lub zmian pytań — nic nie zostało zapisane.', count($missing)), 'decisions', 422);
		}

		// Blokada przed równoległym zastosowaniem tego samego batcha; przerwane zastosowanie można przejąć po 10 min.
		$claimed = $wpdb->query($wpdb->prepare(
			"UPDATE {$table} SET status = 'applying', applied_by = %d, applied_at = %s WHERE id = %d AND (status IN ('previewed', 'partial') OR (status = 'applying' AND applied_at < %s))",
			$userId,
			current_time('mysql', true),
			(int) $batch['id'],
			gmdate('Y-m-d H:i:s', time() - self::APPLY_TAKEOVER)
		));

		if (! $claimed) {
			$fresh = BoardExport::find((int) $project['id'], (int) $session['id'], $batch['uuid'], 'import');

			if ($fresh && $fresh['status'] === 'applied') {
				return ['noop' => true, 'batch' => $fresh];
			}

			throw new ValidationException('apply_in_progress', 'Ten import jest właśnie zapisywany. Odśwież stronę za chwilę.', null, 409);
		}

		$binding = NodeMap::ensureBinding($userId, $project, $session, $doc['board']['file_key'], $doc['board']['page_id']);
		$wpdb->update($table, ['binding_id' => (int) $binding['id']], ['id' => (int) $batch['id']]);
		$result = ['answers_created' => 0, 'answers_updated' => 0, 'questions_updated' => 0, 'kept_app' => 0, 'skipped' => [], 'missing_marked' => 0];
		$tag = substr($batch['uuid'], 0, 8);

		foreach ($plan['items'] as $item) {
			$q = DiscoveryService::findQuestion((int) $project['id'], (int) $session['id'], $item['question']);

			if (! $q) {
				$result['skipped'][] = $item['question'];
				continue;
			}

			if ($item['question_status'] === 'changed' || $item['question_status'] === 'conflict') {
				if (($decisions['q:' . $item['question']] ?? '') === 'board') {
					try {
						$fresh = DiscoveryService::find((int) $project['id'], $session['uuid']);
						DiscoveryService::updateQuestion($userId, $project, $fresh, $q, [
							'text' => $item['question_board'],
							'category' => $q['category'],
							'section' => $q['section_uuid'] ?? '',
							'help' => (string) $q['help'],
							'change_note' => 'Z FigJam (batch ' . $tag . ')',
						], (int) $q['lock_version']);
						$result['questions_updated']++;
						$q = DiscoveryService::findQuestion((int) $project['id'], (int) $session['id'], $item['question']) ?? $q;
					} catch (ValidationException) {
						$result['skipped'][] = $item['question'];
					}
				} else {
					$result['kept_app']++;
				}
			}

			$take = in_array($item['answer_status'], ['new', 'changed'], true)
				|| ($item['answer_status'] === 'conflict' && ($decisions['a:' . $item['question']] ?? '') === 'board');

			if ($item['answer_status'] === 'conflict' && ! $take) {
				$result['kept_app']++;
			}

			if ($take) {
				try {
					$saved = AnswerService::save($userId, $project, $session, $q, [
						'state' => 'answered',
						'text' => $item['answer_board'],
						'source' => 'figjam',
						'source_note' => self::sourceNote($doc['board']['file_key'], $item['answer_node']),
					], (int) $q['answer_version'], ['import_batch_id' => (int) $batch['id']]);

					if ($saved['changed']) {
						$result[$item['answer_status'] === 'new' ? 'answers_created' : 'answers_updated']++;
					}
				} catch (AnswerConflictException | ValidationException) {
					// Odpowiedź zmieniła się (lub pytanie zniknęło) między podglądem a zapisem — nic nie nadpisujemy; ponowny podgląd pokaże stan.
					$result['skipped'][] = $item['question'];
				}
			}

			NodeMap::upsert((int) $project['id'], (int) $binding['id'], 'question', $item['question'], $item['question_node'], (int) $batch['id']);

			if ($item['answer_node']) {
				NodeMap::upsert((int) $project['id'], (int) $binding['id'], 'answer', $item['question'], $item['answer_node'], (int) $batch['id']);
			}
		}

		$missingIds = array_column(array_filter($plan['warnings'], fn ($w) => $w['type'] === 'missing_on_board'), 'map_id');
		NodeMap::markMissing((int) $binding['id'], $missingIds, (int) $batch['id']);
		$result['missing_marked'] = count($missingIds);
		$status = $result['skipped'] ? 'partial' : 'applied';
		$wpdb->update($table, [
			'status' => $status,
			'summary' => wp_json_encode(['counts' => $plan['counts'], 'result' => $result, 'decisions' => $decisions, 'file_key' => $doc['board']['file_key']], JSON_UNESCAPED_UNICODE),
			'applied_at' => current_time('mysql', true),
		], ['id' => (int) $batch['id']]);
		Activity::log($userId, 'figjam.import_apply', 'figjam_batch', $batch['uuid'], (int) $project['id'], ['session' => $session['uuid'], 'status' => $status] + array_diff_key($result, ['skipped' => 1]) + ['skipped' => count($result['skipped'])]);

		return ['noop' => false, 'batch' => BoardExport::find((int) $project['id'], (int) $session['id'], $batch['uuid'], 'import')];
	}

	/**
	 * Plan zmian liczony z treści pliku i bieżącego stanu sesji (bez zapisu).
	 *
	 * @return array{items: array<int, array>, warnings: array<int, array>, counts: array<string, int>}
	 */
	public static function plan(array $project, array $session, array $doc): array
	{
		$pid = (int) $project['id'];
		$sid = (int) $session['id'];
		$active = [];

		foreach (DiscoveryService::questions($sid) as $q) {
			$active[$q['uuid']] = $q;
		}

		$deleted = [];

		foreach (DiscoveryService::questions($sid, 'deleted') as $q) {
			$deleted[$q['uuid']] = $q;
		}

		$binding = NodeMap::binding($sid, $doc['board']['file_key']);
		$map = $binding ? NodeMap::nodes((int) $binding['id']) : [];
		$items = [];
		$warnings = [];
		$present = [];

		foreach ($doc['questions'] as $dq) {
			$uuid = $dq['question_id'];
			$present[$dq['node_id']] = true;

			if ($dq['answer']) {
				$present[$dq['answer']['node_id']] = true;
			}

			if (! isset($active[$uuid])) {
				$warnings[] = ['type' => 'question_deleted', 'question' => $uuid, 'text' => $deleted[$uuid]['text'] ?? ''];
				continue;
			}

			$q = $active[$uuid];
			$items[] = self::item($pid, $q, $dq, $doc['board']['file_key'], $warnings);
		}

		foreach ($map as $row) {
			if ($row['status'] === 'active' && in_array($row['kind'], ['question', 'answer'], true) && ! isset($present[$row['node_id']]) && isset($active[$row['object_uuid']])) {
				$warnings[] = ['type' => 'missing_on_board', 'kind' => $row['kind'], 'question' => $row['object_uuid'], 'node' => $row['node_id'], 'map_id' => (int) $row['id'], 'text' => $active[$row['object_uuid']]['text']];
			}
		}

		$inDoc = array_flip(array_column($doc['questions'], 'question_id'));

		foreach ($active as $uuid => $q) {
			if ((int) $q['selected'] === 1 && ! isset($inDoc[$uuid]) && ! isset($map['question:' . $uuid])) {
				$warnings[] = ['type' => 'not_on_board', 'question' => $uuid, 'text' => $q['text']];
			}
		}

		if ((int) $doc['set_version'] !== (int) $session['set_version']) {
			$warnings[] = ['type' => 'set_changed', 'board' => (int) $doc['set_version'], 'app' => (int) $session['set_version']];
		}

		$counts = ['new' => 0, 'changed' => 0, 'conflict' => 0, 'unchanged' => 0, 'question_changed' => 0, 'question_conflict' => 0, 'warnings' => count($warnings)];

		foreach ($items as $item) {
			$counts[$item['answer_status']] = ($counts[$item['answer_status']] ?? 0) + 1;

			if ($item['question_status'] === 'changed') {
				$counts['question_changed']++;
			} elseif ($item['question_status'] === 'conflict') {
				$counts['question_conflict']++;
			}
		}

		return ['items' => $items, 'warnings' => $warnings, 'counts' => $counts];
	}

	/** @return string[] klucze decyzji wymaganych dla pozycji planu */
	public static function decisionKeys(array $item): array
	{
		$keys = [];

		if (in_array($item['question_status'], ['changed', 'conflict'], true)) {
			$keys[] = 'q:' . $item['question'];
		}

		if ($item['answer_status'] === 'conflict') {
			$keys[] = 'a:' . $item['question'];
		}

		return $keys;
	}

	private static function item(int $pid, array $q, array $dq, string $fileKey, array &$warnings): array
	{
		$flags = [];
		$boardQ = Exchange::clean($dq['text']);
		$versions = array_column(DiscoveryService::questionVersions($pid, (int) $q['id']), 'text', 'version_no');
		$baseQ = $versions[(int) $dq['version']] ?? null;

		if ($boardQ === '') {
			$qStatus = 'unchanged';
			$warnings[] = ['type' => 'question_cleared', 'question' => $q['uuid'], 'text' => $q['text']];
		} elseif (Exchange::same($boardQ, $q['text']) || ($baseQ !== null && Exchange::same($boardQ, $baseQ))) {
			$qStatus = 'unchanged';
		} elseif ($baseQ === null) {
			$qStatus = 'conflict';
		} else {
			$qStatus = (int) $q['version'] === (int) $dq['version'] ? 'changed' : 'conflict';
		}

		if (Exchange::suspicious($dq['text'])) {
			$flags[] = 'question_suspicious';
		}

		$appVersion = (int) $q['answer_version'];
		$appText = $q['answer_state'] === 'answered' ? (string) $q['answer_text'] : '';
		$a = $dq['answer'];
		$boardA = '';
		$aStatus = 'no_slot';

		if ($a === null) {
			$warnings[] = ['type' => 'no_answer_slot', 'question' => $q['uuid'], 'text' => $q['text']];
		} else {
			$boardA = Exchange::clean($a['text']);

			if (Exchange::suspicious($a['text'])) {
				$flags[] = 'answer_suspicious';
			}

			if ($boardA !== trim(preg_replace("/\r\n?/", "\n", $a['text']))) {
				$flags[] = 'markup_removed';
			}

			if (mb_strlen($boardA) > Exchange::ANSWER_MAX) {
				$boardA = mb_substr($boardA, 0, Exchange::ANSWER_MAX);
			}

			$base = (int) ($a['base_version'] ?? 0);
			$baseText = '';

			// Bieżąca wersja w aplikacji pochodzi z tej samej karteczki (wcześniejszy import) — to ona jest bazą dalszej edycji na boardzie.
			if ($q['answer_source'] === 'figjam' && (string) $q['answer_source_note'] === self::sourceNote($fileKey, $a['node_id'])) {
				$base = $appVersion;
			}

			if ($base > 0) {
				foreach (AnswerService::history($pid, (int) $q['id']) as $h) {
					if ((int) $h['version_no'] === $base) {
						$baseText = $h['state'] === 'answered' ? (string) $h['text'] : '';
					}
				}
			}

			if ($boardA === '') {
				$aStatus = 'unchanged';

				if ($appText !== '' && ! Exchange::same($baseText, '')) {
					$warnings[] = ['type' => 'answer_cleared', 'question' => $q['uuid'], 'text' => $q['text']];
				}
			} elseif (Exchange::same($boardA, $appText)) {
				$aStatus = 'unchanged';
			} elseif ($appVersion === $base) {
				$aStatus = $appVersion === 0 || $appText === '' ? 'new' : 'changed';
			} elseif (Exchange::same($boardA, $baseText)) {
				$aStatus = 'unchanged';
			} else {
				$aStatus = 'conflict';
			}
		}

		return [
			'question' => $q['uuid'],
			'question_node' => $dq['node_id'],
			'question_text' => $q['text'],
			'question_board' => $boardQ,
			'question_version' => (int) $q['version'],
			'question_board_version' => (int) $dq['version'],
			'question_status' => $qStatus,
			'answer_node' => $a['node_id'] ?? null,
			'answer_board' => $boardA,
			'answer_app' => $appText,
			'answer_app_state' => $q['answer_state'],
			'answer_app_version' => $appVersion,
			'answer_base_version' => $a['base_version'] ?? null,
			'answer_status' => $aStatus,
			'flags' => $flags,
		];
	}

	private static function checkScope(array $project, array $session, array $doc): void
	{
		global $wpdb;

		if ($doc['project_id'] !== $project['uuid'] || $doc['session_id'] !== $session['uuid']) {
			throw new ImportRejected('scope', ['Plik: projekt ' . $doc['project_id'] . ', sesja ' . $doc['session_id'] . '. Wybierz właściwą sesję albo wyeksportuj tę sesję ponownie.'], 422);
		}

		$ids = array_column($doc['questions'], 'question_id');
		$nodes = array_merge(array_column($doc['questions'], 'node_id'), array_filter(array_map(fn ($q) => $q['answer']['node_id'] ?? null, $doc['questions'])));

		if (count($ids) !== count(array_unique($ids)) || count($nodes) !== count(array_unique($nodes))) {
			throw new ImportRejected('duplicate', ['Każde pytanie i każdy node może wystąpić w pliku tylko raz.']);
		}

		if ($ids) {
			$known = $wpdb->get_col($wpdb->prepare(
				'SELECT uuid FROM ' . Tables::name('discovery_questions') . ' WHERE project_id = %d AND session_id = %d AND uuid IN (' . implode(',', array_fill(0, count($ids), '%s')) . ')',
				(int) $project['id'],
				(int) $session['id'],
				...$ids
			));
			$unknown = array_values(array_diff($ids, $known));

			if ($unknown) {
				throw new ImportRejected('unknown_question', array_map(fn ($u) => 'Pytanie ' . $u . ' nie należy do tej sesji.', array_slice($unknown, 0, 10)));
			}
		}
	}

	private static function sourceNote(string $fileKey, string $nodeId): string
	{
		return 'FigJam ' . $fileKey . ' · node ' . $nodeId;
	}

	private static function hashPlan(array $plan): string
	{
		return hash('sha256', (string) wp_json_encode([$plan['items'], array_map(fn ($w) => array_diff_key($w, ['map_id' => 1]), $plan['warnings'])]));
	}
}
